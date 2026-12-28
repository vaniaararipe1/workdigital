<?php
/** Fila de envio e serviço de entrega. */
defined( 'ABSPATH' ) || exit;

function wdm_campanha( $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wdm_t( 'campanhas' ) . ' WHERE id=%d', $id ) );
}

/** Condição SQL dos destinatários: ativos e, se houver tags escolhidas, com pelo menos uma delas. */
function wdm_sql_publico( array $tags ) {
	global $wpdb;
	$sql = "c.status='ativo'";
	if ( $tags ) {
		$marcas = implode( ',', array_fill( 0, count( $tags ), '%s' ) );
		$sql   .= $wpdb->prepare( ' AND c.id IN (SELECT contato_id FROM ' . wdm_t( 'tags' ) . " WHERE tag IN ($marcas))", $tags );
	}
	return $sql;
}

function wdm_contar_publico( array $tags ) {
	global $wpdb;
	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . wdm_t( 'contatos' ) . ' c WHERE ' . wdm_sql_publico( $tags ) );
}

/** Agenda (ou envia já, com $quando = agora). Devolve true ou uma mensagem de erro. */
function wdm_agendar( $id, $quando ) {
	global $wpdb;
	$k = wdm_campanha( $id );
	if ( ! $k || ! in_array( $k->status, array( 'rascunho', 'agendada' ), true ) ) {
		return 'Esta campanha já foi enviada ou está em envio.';
	}
	if ( '' === trim( $k->assunto ) || '' === trim( wp_strip_all_tags( $k->corpo ) ) ) {
		return 'Preencha o assunto e o conteúdo antes de enviar.';
	}
	if ( ! wdm_contar_publico( (array) json_decode( $k->publico, true ) ) ) {
		return 'Nenhum contato ativo corresponde ao público escolhido.';
	}
	if ( 'brevo' === wdm_config( 'modo' ) && ! wdm_config( 'brevo_chave' ) ) {
		return 'Informe a chave da Brevo em Configurações.';
	}
	$wpdb->update( wdm_t( 'campanhas' ), array( 'status' => 'agendada', 'agendada_para' => $quando, 'modo' => wdm_config( 'modo' ), 'aviso' => '' ), array( 'id' => $id ) );
	return true;
}

/** Envia uma mensagem. ok | id | erro | repetir (falha temporária) | parar (problema na conta: pausa a campanha). */
function wdm_entregar( $modo, $para, $nome, array $msg, $envio_id = 0 ) {
	if ( 'brevo' !== $modo ) {
		return array( 'ok' => true, 'id' => '' );
	}
	$cfg   = wdm_config();
	$dados = array(
		'sender'      => array( 'name' => mb_substr( $cfg['remetente_nome'], 0, 70 ), 'email' => $cfg['remetente_email'] ),
		'to'          => array( array_filter( array( 'email' => $para, 'name' => $nome ) ) ),
		'replyTo'     => array( 'email' => $cfg['responder_para'] ),
		'subject'     => $msg['assunto'],
		'htmlContent' => $msg['html'],
		'textContent' => $msg['texto'],
		'tags'        => array( 'wd-mailing' ),
	);
	if ( $envio_id ) {
		$dados['headers'] = array(
			'X-Mailin-custom'       => "wdm:$envio_id",
			'List-Unsubscribe'      => '<' . $msg['sair'] . '>',
			'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
		);
	}
	$r = wp_remote_post( 'https://api.brevo.com/v3/smtp/email', array(
		'timeout' => 20,
		'headers' => array( 'api-key' => $cfg['brevo_chave'], 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
		'body'    => wp_json_encode( $dados ),
	) );
	if ( is_wp_error( $r ) ) {
		$m = $r->get_error_message();
		// Se o tempo esgotou, o email pode ter saído. Melhor registrar o erro do que mandar duas vezes.
		$incerto = false !== stripos( $m, 'timed out' ) || false !== stripos( $m, 'cURL error 28' );
		return array( 'ok' => false, 'erro' => $incerto ? 'Sem resposta do serviço: não dá para confirmar se saiu.' : $m, 'repetir' => ! $incerto );
	}
	$codigo = (int) wp_remote_retrieve_response_code( $r );
	$corpo  = json_decode( wp_remote_retrieve_body( $r ), true );
	if ( $codigo >= 200 && $codigo < 300 ) {
		return array( 'ok' => true, 'id' => trim( (string) ( $corpo['messageId'] ?? '' ), '<>' ) );
	}
	$tipo = strtolower( str_replace( ' ', '_', (string) ( $corpo['code'] ?? '' ) ) );
	$erro = "Brevo $codigo: " . ( $corpo['message'] ?? 'erro sem descrição' );
	if ( in_array( $codigo, array( 401, 402, 403 ), true ) || in_array( $tipo, array( 'unauthorized', 'not_enough_credits', 'insufficient_credits', 'permission_denied' ), true ) ) {
		return array( 'ok' => false, 'erro' => $erro, 'parar' => true );
	}
	return array( 'ok' => false, 'erro' => $erro, 'repetir' => 429 === $codigo || $codigo >= 500 );
}

/** Quantos ainda podem sair nas últimas 24 h, dentro do limite da conta. */
function wdm_saldo_diario() {
	global $wpdb;
	$usados = (int) $wpdb->get_var( $wpdb->prepare(
		'SELECT COUNT(*) FROM ' . wdm_t( 'envios' ) . ' e JOIN ' . wdm_t( 'campanhas' ) . " k ON k.id=e.campanha_id WHERE k.modo='brevo' AND e.enviado_em > %s",
		gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
	) );
	return max( 0, (int) wdm_config( 'limite_diario' ) - $usados );
}

function wdm_pausar( $id, $aviso ) {
	global $wpdb;
	$wpdb->update( wdm_t( 'campanhas' ), array( 'status' => 'pausada', 'aviso' => $aviso ), array( 'id' => $id ) );
}

add_action( 'wdm_tick', 'wdm_processar' );

/** Roda a cada minuto. A trava impede que duas execuções enviem ao mesmo tempo. */
function wdm_processar( $lote = 25 ) {
	global $wpdb;
	$trava = 'wdm_' . substr( md5( DB_NAME . $wpdb->prefix ), 0, 20 );
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $trava ) ) ) {
		return 0;
	}
	try {
		return wdm_processar_lote( $lote );
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $trava ) );
	}
}

function wdm_processar_lote( $lote ) {
	global $wpdb;
	$tk = wdm_t( 'campanhas' );
	$te = wdm_t( 'envios' );
	$tc = wdm_t( 'contatos' );
	update_option( 'wdm_ultimo_tick', time(), false );

	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $tk WHERE status='agendada' AND agendada_para <= %s", wdm_agora() ) ) as $k ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $te (campanha_id,contato_id) SELECT %d, c.id FROM $tc c WHERE ", $k->id ) . wdm_sql_publico( (array) json_decode( $k->publico, true ) ) );
		$wpdb->update( $tk, array( 'status' => 'enviando', 'iniciada_em' => wdm_agora() ), array( 'id' => $k->id ) );
	}

	// Interrompidos no meio (queda do servidor): podem ter saído, então não repetimos.
	$wpdb->query( $wpdb->prepare( "UPDATE $te SET status='erro', erro='Envio interrompido: não dá para confirmar se saiu.' WHERE status='enviando' AND tentado_em < %s", gmdate( 'Y-m-d H:i:s', time() - 600 ) ) );

	$inicio = time();
	$feitos = 0;
	foreach ( $wpdb->get_results( "SELECT * FROM $tk WHERE status='enviando' ORDER BY iniciada_em, id" ) as $k ) {
		$vagas = $lote - $feitos;
		if ( 'brevo' === $k->modo ) {
			$vagas = min( $vagas, wdm_saldo_diario() );
		}
		$fila = $vagas > 0 ? $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM $te WHERE campanha_id=%d AND status='pendente' AND (tentado_em IS NULL OR tentado_em < %s) ORDER BY id LIMIT %d",
			$k->id, gmdate( 'Y-m-d H:i:s', time() - 300 ), $vagas
		) ) : array();
		$erros_seguidos = 0;
		foreach ( $fila as $e ) {
			if ( time() - $inicio > 40 || 'enviando' !== $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $tk WHERE id=%d", $k->id ) ) ) {
				break;
			}
			$c = wdm_contato( $e->contato_id );
			if ( ! $c || 'ativo' !== $c->status ) { // Saiu da lista depois que a fila foi montada.
				$wpdb->update( $te, array( 'status' => 'cancelado', 'erro' => 'Contato não está mais ativo' ), array( 'id' => $e->id ) );
				continue;
			}
			if ( ! $wpdb->query( $wpdb->prepare( "UPDATE $te SET status='enviando', tentativas=tentativas+1, tentado_em=%s WHERE id=%d AND status='pendente'", wdm_agora(), $e->id ) ) ) {
				continue;
			}
			$r = wdm_entregar( $k->modo, $c->email, $c->nome, wdm_montar( $k, $c, (int) $e->id ), (int) $e->id );
			$feitos++;
			if ( $r['ok'] ) {
				$erros_seguidos = 0;
				$wpdb->query( $wpdb->prepare(
					"UPDATE $te SET status=IF(status='enviando',%s,status), mensagem_id=%s, enviado_em=%s, erro='' WHERE id=%d",
					'brevo' === $k->modo ? 'enviado' : 'simulado', $r['id'], wdm_agora(), $e->id
				) );
				continue;
			}
			$erro = mb_substr( $r['erro'], 0, 250 );
			if ( ! empty( $r['parar'] ) ) {
				$wpdb->update( $te, array( 'status' => 'pendente', 'tentado_em' => null ), array( 'id' => $e->id ) );
				wdm_pausar( $k->id, $erro );
				break;
			}
			$repetir = ! empty( $r['repetir'] ) && $e->tentativas < 2;
			$wpdb->update( $te, array( 'status' => $repetir ? 'pendente' : 'erro', 'erro' => $erro ), array( 'id' => $e->id ) );
			if ( ++$erros_seguidos >= 3 ) { // Provável problema geral (remetente, serviço fora do ar): não queimar a lista.
				wdm_pausar( $k->id, "Três erros seguidos. Último: $erro" );
				break;
			}
		}
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $te WHERE campanha_id=%d AND status IN ('pendente','enviando')", $k->id ) ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $tk SET status='concluida', concluida_em=%s WHERE id=%d AND status='enviando'", wdm_agora(), $k->id ) );
		}
	}
	return $feitos;
}

function wdm_resultados( $campanha_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) total,
		COALESCE(SUM(status='pendente' OR status='enviando'),0) fila,
		COALESCE(SUM(enviado_em IS NOT NULL),0) enviados,
		COALESCE(SUM(entregue_em IS NOT NULL),0) entregues,
		COALESCE(SUM(aberto_em IS NOT NULL),0) abertos,
		COALESCE(SUM(clicado_em IS NOT NULL),0) clicados,
		COALESCE(SUM(descadastrado_em IS NOT NULL),0) descadastros,
		COALESCE(SUM(status IN ('erro','rejeitado')),0) erros
		FROM " . wdm_t( 'envios' ) . ' WHERE campanha_id=%d', $campanha_id ) );
}
