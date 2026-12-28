<?php
/** Endereços públicos dos emails (clique, abertura, descadastro) e avisos da Brevo. */
defined( 'ABSPATH' ) || exit;

add_action( 'init', 'wdm_rota_publica', 20 );

function wdm_rota_publica() {
	if ( empty( $_GET['wdm'] ) || ! is_string( $_GET['wdm'] ) ) {
		return;
	}
	$g = function ( $k ) {
		return isset( $_GET[ $k ] ) && is_scalar( $_GET[ $k ] ) ? (string) wp_unslash( $_GET[ $k ] ) : '';
	};
	$e = (int) $g( 'e' );
	defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );
	do_action( 'litespeed_control_set_nocache', 'wd-mailing' );
	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );

	global $wpdb;
	$te = wdm_t( 'envios' );
	switch ( $g( 'wdm' ) ) {
		case 'abriu':
			if ( hash_equals( wdm_assinar( "abriu:$e" ), $g( 'h' ) ) ) {
				$wpdb->query( $wpdb->prepare( "UPDATE $te SET aberto_em=%s WHERE id=%d AND aberto_em IS NULL", wdm_agora(), $e ) );
			}
			header( 'Content-Type: image/gif' );
			echo base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' );
			exit;

		case 'clique':
			$l   = (int) $g( 'l' );
			$url = hash_equals( wdm_assinar( "clique:$e:$l" ), $g( 'h' ) ) ? $wpdb->get_var( $wpdb->prepare( 'SELECT url FROM ' . wdm_t( 'links' ) . ' WHERE id=%d', $l ) ) : '';
			if ( $url ) {
				$wpdb->query( $wpdb->prepare( "UPDATE $te SET clicado_em=COALESCE(clicado_em,%s), aberto_em=COALESCE(aberto_em,%s) WHERE id=%d", wdm_agora(), wdm_agora(), $e ) );
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . wdm_t( 'links' ) . ' SET cliques=cliques+1 WHERE id=%d', $l ) );
			}
			// O destino vem do banco e só com assinatura válida: não serve para redirecionar a sites de terceiros.
			wp_redirect( $url ?: home_url( '/' ), 302, 'WD Mailing' ); // phpcs:ignore
			exit;

		case 'sair':
			$c = (int) $g( 'c' );
			if ( ! hash_equals( wdm_assinar( "sair:$c:$e" ), $g( 'h' ) ) ) {
				wdm_pagina( 'Link inválido', '<p>Este link está incompleto. Responda ao email que você recebeu e nós removemos o seu endereço.</p>', 400 );
			}
			// GET só mostra o botão: antivírus de email abrem links sozinhos e descadastrariam a pessoa sem querer.
			if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
				wdm_bloquear_contato( $c, 'descadastrado', "Pelo link do email (envio $e)" );
				$wpdb->query( $wpdb->prepare( "UPDATE $te SET descadastrado_em=COALESCE(descadastrado_em,%s) WHERE id=%d AND contato_id=%d", wdm_agora(), $e, $c ) );
				wdm_pagina( 'Pronto, você saiu da lista', '<p>Você não receberá mais emails de novidades da Work Digital.</p>' );
			}
			wdm_pagina( 'Sair da lista de emails', '<p>Quer parar de receber os emails de novidades da Work Digital?</p><form method="post"><button>Sim, quero sair da lista</button></form>' );
	}
	wp_safe_redirect( home_url( '/' ) );
	exit;
}

function wdm_pagina( $titulo, $html, $codigo = 200 ) {
	status_header( $codigo );
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $titulo ) . ' · Work Digital</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f3f1f8;font:16px/1.6 Arial,Helvetica,sans-serif;color:#3a3846}main{background:#fff;border-radius:12px;padding:40px;margin:16px;max-width:440px;text-align:center}img{width:150px;height:auto}h1{font-size:24px;line-height:1.3;color:#262626}button{font:inherit;font-weight:bold;background:#6025e1;color:#fff;border:0;border-radius:8px;padding:14px 26px;cursor:pointer}button:focus-visible{outline:3px solid #262626;outline-offset:3px}</style></head><body><main><img src="' . esc_url( plugins_url( 'assets/logo.png', WDM_ARQUIVO ) ) . '" alt="Work Digital"><h1>' . esc_html( $titulo ) . '</h1>' . $html . '</main></body></html>'; // phpcs:ignore -- $html é fixo no código.
	exit;
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'wd-mailing/v1', '/brevo', array(
		'methods'             => 'POST',
		'permission_callback' => function ( $r ) {
			return hash_equals( (string) get_option( 'wdm_token_webhook' ), (string) $r->get_param( 'token' ) );
		},
		'callback'            => function ( $r ) {
			$dados = $r->get_json_params();
			foreach ( isset( $dados['event'] ) ? array( $dados ) : (array) $dados as $ev ) {
				if ( is_array( $ev ) ) {
					wdm_evento_brevo( $ev );
				}
			}
			return array( 'ok' => true );
		},
	) );
} );

function wdm_evento_brevo( array $ev ) {
	global $wpdb;
	$te = wdm_t( 'envios' );
	if ( preg_match( '/^wdm:(\d+)$/', (string) ( $ev['X-Mailin-custom'] ?? '' ), $m ) ) {
		$envio = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $te WHERE id=%d", $m[1] ) );
	} else {
		$id    = trim( (string) ( $ev['message-id'] ?? '' ), '<>' );
		$envio = $id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $te WHERE mensagem_id=%s", $id ) ) : null;
	}
	if ( ! $envio ) {
		return;
	}
	$motivo = mb_substr( sanitize_text_field( (string) ( $ev['reason'] ?? '' ) ), 0, 200 );
	switch ( $ev['event'] ?? '' ) {
		case 'delivered':
			$wpdb->update( $te, array( 'status' => 'entregue', 'entregue_em' => wdm_agora(), 'erro' => '' ), array( 'id' => $envio->id ) );
			break;
		case 'hard_bounce':
		case 'invalid_email':
			$wpdb->update( $te, array( 'status' => 'rejeitado', 'erro' => $motivo ?: 'Endereço não existe' ), array( 'id' => $envio->id ) );
			wdm_bloquear_contato( $envio->contato_id, 'invalido', $motivo );
			break;
		case 'soft_bounce':
		case 'blocked':
			$wpdb->update( $te, array( 'status' => 'rejeitado', 'erro' => $motivo ?: 'Recusado pelo servidor de destino' ), array( 'id' => $envio->id ) );
			break;
		case 'spam':
			wdm_bloquear_contato( $envio->contato_id, 'reclamou', 'Marcou o email como spam' );
			break;
		case 'unsubscribed':
			wdm_bloquear_contato( $envio->contato_id, 'descadastrado', 'Pela Brevo' );
			$wpdb->query( $wpdb->prepare( "UPDATE $te SET descadastrado_em=COALESCE(descadastrado_em,%s) WHERE id=%d", wdm_agora(), $envio->id ) );
			break;
	}
}
