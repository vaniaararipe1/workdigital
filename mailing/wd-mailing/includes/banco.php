<?php
/** Tabelas, configurações e utilitários. Datas são sempre gravadas em UTC. */
defined( 'ABSPATH' ) || exit;

function wdm_t( $nome ) {
	global $wpdb;
	return $wpdb->prefix . 'wdm_' . $nome;
}

function wdm_agora() {
	return gmdate( 'Y-m-d H:i:s' );
}

function wdm_data( $utc ) {
	return $utc ? wp_date( 'd/m/Y H:i', strtotime( $utc . ' UTC' ) ) : '—';
}

function wdm_instalar() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$c = $wpdb->get_charset_collate();
	dbDelta( 'CREATE TABLE ' . wdm_t( 'contatos' ) . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		email varchar(190) NOT NULL,
		nome varchar(190) NOT NULL DEFAULT '',
		empresa varchar(190) NOT NULL DEFAULT '',
		telefone varchar(60) NOT NULL DEFAULT '',
		status varchar(20) NOT NULL DEFAULT 'sem_consentimento',
		origem varchar(190) NOT NULL DEFAULT '',
		consentimento_em datetime DEFAULT NULL,
		criado_em datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY email (email),
		KEY status (status)
	) $c;" );
	dbDelta( 'CREATE TABLE ' . wdm_t( 'tags' ) . " (
		contato_id bigint(20) unsigned NOT NULL,
		tag varchar(60) NOT NULL,
		PRIMARY KEY  (contato_id,tag),
		KEY tag (tag)
	) $c;" );
	dbDelta( 'CREATE TABLE ' . wdm_t( 'historico' ) . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		contato_id bigint(20) unsigned NOT NULL,
		tipo varchar(40) NOT NULL,
		detalhe text NOT NULL,
		criado_em datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY contato_id (contato_id)
	) $c;" );
	dbDelta( 'CREATE TABLE ' . wdm_t( 'bloqueios' ) . " (
		hash char(64) NOT NULL,
		motivo varchar(20) NOT NULL,
		criado_em datetime NOT NULL,
		PRIMARY KEY  (hash)
	) $c;" );
	dbDelta( 'CREATE TABLE ' . wdm_t( 'campanhas' ) . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		nome varchar(190) NOT NULL,
		assunto varchar(250) NOT NULL DEFAULT '',
		previa varchar(250) NOT NULL DEFAULT '',
		corpo longtext NOT NULL,
		publico text NOT NULL,
		status varchar(20) NOT NULL DEFAULT 'rascunho',
		modo varchar(20) NOT NULL DEFAULT '',
		aviso text NOT NULL,
		agendada_para datetime DEFAULT NULL,
		iniciada_em datetime DEFAULT NULL,
		concluida_em datetime DEFAULT NULL,
		criado_em datetime NOT NULL,
		PRIMARY KEY  (id),
		KEY status (status)
	) $c;" );
	dbDelta( 'CREATE TABLE ' . wdm_t( 'envios' ) . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		campanha_id bigint(20) unsigned NOT NULL,
		contato_id bigint(20) unsigned NOT NULL,
		status varchar(20) NOT NULL DEFAULT 'pendente',
		mensagem_id varchar(190) NOT NULL DEFAULT '',
		erro varchar(250) NOT NULL DEFAULT '',
		tentativas tinyint(3) unsigned NOT NULL DEFAULT 0,
		tentado_em datetime DEFAULT NULL,
		enviado_em datetime DEFAULT NULL,
		entregue_em datetime DEFAULT NULL,
		aberto_em datetime DEFAULT NULL,
		clicado_em datetime DEFAULT NULL,
		descadastrado_em datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY campanha_contato (campanha_id,contato_id),
		KEY status (status),
		KEY mensagem_id (mensagem_id),
		KEY enviado_em (enviado_em)
	) $c;" );
	dbDelta( 'CREATE TABLE ' . wdm_t( 'links' ) . " (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		campanha_id bigint(20) unsigned NOT NULL,
		hash char(32) NOT NULL,
		url text NOT NULL,
		cliques int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (id),
		UNIQUE KEY campanha_hash (campanha_id,hash)
	) $c;" );

	add_option( 'wdm_segredo', wp_generate_password( 48, false ), '', false );
	add_option( 'wdm_token_webhook', wp_generate_password( 32, false ), '', false );
	update_option( 'wdm_versao', WDM_VERSAO );
}

function wdm_config( $chave = null ) {
	$cfg = wp_parse_args( get_option( 'wdm_config', array() ), array(
		'modo'            => 'simulado',
		'ligar_site'      => 0,
		'brevo_chave'     => '',
		'remetente_nome'  => 'Work Digital',
		'remetente_email' => 'hello@workdigital.art.br',
		'responder_para'  => 'hello@workdigital.art.br',
		'limite_diario'   => 280,
		'rodape'          => 'Work Digital Ltda. · CNPJ 39.401.972/0001-23 · Santos – SP',
	) );
	if ( defined( 'WDM_BREVO_CHAVE' ) && WDM_BREVO_CHAVE ) {
		$cfg['brevo_chave'] = WDM_BREVO_CHAVE;
	}
	return null === $chave ? $cfg : $cfg[ $chave ];
}

/** Assinatura curta para links públicos: impede que alguém troque o ID na URL. */
function wdm_assinar( $dados ) {
	return substr( hash_hmac( 'sha256', $dados, (string) get_option( 'wdm_segredo' ) ), 0, 32 );
}

add_filter( 'cron_schedules', function ( $s ) {
	$s['wdm_minuto'] = array( 'interval' => 60, 'display' => 'A cada minuto (WD Mailing)' );
	return $s;
} );

add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'wdm_tick' ) ) {
		wp_schedule_event( time(), 'wdm_minuto', 'wdm_tick' );
	}
} );
