<?php
/**
 * Plugin Name: WD Mailing
 * Description: Email marketing da Work Digital: contatos, campanhas, agendamento, relatórios e descadastro, ligado ao formulário do site.
 * Version: 1.0.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Work Digital
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'WDM_VERSAO', '1.0.0' );
define( 'WDM_ARQUIVO', __FILE__ );
define( 'WDM_TEXTO_CONSENTIMENTO', 'Quero receber conteúdos e novidades da Work Digital por e-mail (opcional). Posso cancelar quando quiser.' );

foreach ( array( 'banco', 'contatos', 'mensagem', 'envio', 'publico', 'site', 'admin' ) as $wdm_parte ) {
	require __DIR__ . "/includes/$wdm_parte.php";
}

register_activation_hook( __FILE__, 'wdm_instalar' );
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'wdm_tick' );
} );

add_action( 'plugins_loaded', function () {
	if ( get_option( 'wdm_versao' ) !== WDM_VERSAO ) {
		wdm_instalar();
	}
} );
