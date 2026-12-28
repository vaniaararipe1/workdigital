<?php
/** Ligação com o site: formulário de contato existente e formulário de newsletter. */
defined( 'ABSPATH' ) || exit;

/**
 * Só funciona com a opção "Formulário do site" ligada em Configurações (nasce desligada).
 * Todo envio bem-sucedido do formulário de contato (/wd/v1/contato, do tema) entra no mailing.
 * Quem marcou a caixinha entra como ativo; quem não marcou fica guardado, mas não recebe campanhas.
 */
add_filter( 'rest_request_after_callbacks', function ( $resposta, $handler, $pedido ) {
	if ( ! wdm_config( 'ligar_site' ) || 'POST' !== $pedido->get_method() || '/wd/v1/contato' !== untrailingslashit( strtolower( $pedido->get_route() ) ) ) {
		return $resposta;
	}
	if ( is_wp_error( $resposta ) || ( $resposta instanceof WP_REST_Response && $resposta->get_status() >= 400 ) ) {
		return $resposta;
	}
	try {
		$campo = function ( $k ) use ( $pedido ) {
			$v = $pedido->get_param( $k );
			return is_scalar( $v ) ? (string) $v : '';
		};
		$aceite = '1' === $campo( 'marketing' );
		wdm_salvar_contato(
			array( 'email' => $campo( 'email' ), 'nome' => $campo( 'nome' ), 'empresa' => $campo( 'empresa' ), 'origem' => 'Formulário de contato', 'tags' => array( 'site' ) ),
			array( 'aceite' => $aceite, 'proprio' => true, 'prova' => 'Formulário de contato: "' . WDM_TEXTO_CONSENTIMENTO . '" Política: ' . get_privacy_policy_url() )
		);
	} catch ( \Throwable $t ) {
		error_log( 'WD Mailing: ' . $t->getMessage() ); // O formulário de contato nunca pode falhar por causa do mailing.
	}
	return $resposta;
}, 10, 3 );

/** [wd_newsletter] em qualquer página. */
add_shortcode( 'wd_newsletter', function ( $a ) {
	$a  = shortcode_atts( array( 'botao' => 'Quero receber' ), $a );
	$id = wp_unique_id( 'wdm-' );
	wp_enqueue_script( 'wdm-newsletter', plugins_url( 'assets/newsletter.js', WDM_ARQUIVO ), array(), WDM_VERSAO, true );
	wp_enqueue_style( 'wdm-newsletter', plugins_url( 'assets/newsletter.css', WDM_ARQUIVO ), array(), WDM_VERSAO );
	return '<form class="wdm-news" data-url="' . esc_url( rest_url( 'wd-mailing/v1/cadastro' ) ) . '">'
		. '<div class="wdm-news-campos"><p><label for="' . $id . 'n">Nome</label><input id="' . $id . 'n" name="nome" autocomplete="name"></p>'
		. '<p><label for="' . $id . 'e">Email</label><input id="' . $id . 'e" name="email" type="email" autocomplete="email" required></p>'
		. '<p class="wdm-news-extra" aria-hidden="true"><label>Não preencha<input name="site_url" tabindex="-1" autocomplete="off"></label></p>'
		. '<button type="submit">' . esc_html( $a['botao'] ) . '</button></div>'
		. '<p class="wdm-news-aviso">Ao se cadastrar, você aceita receber conteúdos e novidades da Work Digital por email. Você pode sair quando quiser. <a href="' . esc_url( get_privacy_policy_url() ) . '">Política de Privacidade</a></p>'
		. '<p class="wdm-news-retorno" role="status"></p></form>';
} );

add_action( 'rest_api_init', function () {
	register_rest_route( 'wd-mailing/v1', '/cadastro', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true', // Público; sem nonce porque as páginas ficam em cache.
		'callback'            => function ( $r ) {
			$ok = array( 'mensagem' => 'Cadastro feito. Obrigada!' );
			if ( '' !== (string) $r->get_param( 'site_url' ) ) {
				return $ok; // Robô caiu na armadilha.
			}
			$chave = 'wdm_ip_' . md5( ( $_SERVER['REMOTE_ADDR'] ?? '' ) . get_option( 'wdm_segredo' ) );
			$n     = (int) get_transient( $chave );
			if ( $n >= 10 ) {
				return new WP_Error( 'limite', 'Muitas tentativas. Tente de novo daqui a uma hora.', array( 'status' => 429 ) );
			}
			set_transient( $chave, $n + 1, HOUR_IN_SECONDS );
			if ( ! wdm_normalizar_email( $r->get_param( 'email' ) ) ) {
				return new WP_Error( 'email', 'Confira o email digitado.', array( 'status' => 400 ) );
			}
			wdm_salvar_contato(
				array( 'email' => $r->get_param( 'email' ), 'nome' => (string) $r->get_param( 'nome' ), 'origem' => 'Newsletter do site', 'tags' => array( 'site', 'newsletter' ) ),
				array( 'aceite' => true, 'proprio' => true, 'prova' => 'Newsletter: "Ao se cadastrar, você aceita receber conteúdos e novidades da Work Digital por email." Política: ' . get_privacy_policy_url() )
			);
			return $ok;
		},
		'args'                => array(
			'email'    => array( 'type' => 'string', 'required' => true ),
			'nome'     => array( 'type' => 'string', 'default' => '' ),
			'site_url' => array( 'type' => 'string', 'default' => '' ),
		),
	) );
} );
