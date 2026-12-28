<?php
/** Telas do painel. Todas as ações exigem administrador e nonce. */
defined( 'ABSPATH' ) || exit;

function wdm_status_campanha() {
	return array( 'rascunho' => 'Rascunho', 'agendada' => 'Agendada', 'enviando' => 'Enviando', 'pausada' => 'Pausada', 'concluida' => 'Concluída' );
}

function wdm_admin_url( $pagina = 'wdm', array $args = array() ) {
	return add_query_arg( array( 'page' => $pagina ) + $args, admin_url( 'admin.php' ) );
}

function wdm_campos_acao( $acao, $id = 0 ) {
	echo '<input type="hidden" name="action" value="wdm"><input type="hidden" name="acao" value="' . esc_attr( $acao ) . '"><input type="hidden" name="id" value="' . (int) $id . '">';
	wp_nonce_field( "wdm_$acao" );
}

/** Botão isolado, para ações de um clique. */
function wdm_botao( $acao, $id, $rotulo, $confirmar = '', $classe = 'button' ) {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
	wdm_campos_acao( $acao, $id );
	echo '<button class="' . esc_attr( $classe ) . '"' . ( $confirmar ? ' onclick="return confirm(\'' . esc_js( $confirmar ) . '\')"' : '' ) . '>' . esc_html( $rotulo ) . '</button></form> ';
}

add_action( 'admin_menu', function () {
	$paginas = array(
		add_menu_page( 'Mailing', 'Mailing', 'manage_options', 'wdm', 'wdm_tela_campanhas', 'dashicons-email-alt', 26 ),
		add_submenu_page( 'wdm', 'Campanhas', 'Campanhas', 'manage_options', 'wdm', 'wdm_tela_campanhas' ),
		add_submenu_page( 'wdm', 'Contatos', 'Contatos', 'manage_options', 'wdm-contatos', 'wdm_tela_contatos' ),
		add_submenu_page( 'wdm', 'Importar', 'Importar', 'manage_options', 'wdm-importar', 'wdm_tela_importar' ),
		add_submenu_page( 'wdm', 'Configurações', 'Configurações', 'manage_options', 'wdm-config', 'wdm_tela_config' ),
	);
	foreach ( array_unique( $paginas ) as $p ) {
		add_action( "admin_print_styles-$p", function () {
			wp_enqueue_style( 'wdm-admin', plugins_url( 'assets/admin.css', WDM_ARQUIVO ), array(), WDM_VERSAO );
		} );
	}
} );

function wdm_topo( $titulo, $botao = '' ) {
	echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html( $titulo ) . '</h1> ' . $botao . '<hr class="wp-header-end">'; // phpcs:ignore -- $botao é montado com escape.
	$aviso = get_transient( 'wdm_aviso_' . get_current_user_id() );
	if ( $aviso ) {
		delete_transient( 'wdm_aviso_' . get_current_user_id() );
		echo '<div class="notice notice-' . esc_attr( $aviso[0] ) . '"><p>' . esc_html( $aviso[1] ) . '</p></div>';
	}
	if ( 'simulado' === wdm_config( 'modo' ) ) {
		echo '<div class="notice notice-warning"><p><strong>Modo simulação:</strong> as campanhas percorrem todo o processo, mas nenhum email sai. Para enviar de verdade, conecte a Brevo em <a href="' . esc_url( wdm_admin_url( 'wdm-config' ) ) . '">Configurações</a>.</p></div>';
	}
}

/* ---------- Ações ---------- */

add_action( 'admin_post_wdm', function () {
	$acao = sanitize_key( $_POST['acao'] ?? '' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Sem permissão.', 403 );
	}
	check_admin_referer( "wdm_$acao" );
	$f = "wdm_acao_$acao";
	if ( ! function_exists( $f ) ) {
		wp_die( 'Ação desconhecida.', 400 );
	}
	$p                     = wp_unslash( $_POST );
	list( $tipo, $texto, $url ) = $f( (int) ( $p['id'] ?? 0 ), $p );
	set_transient( 'wdm_aviso_' . get_current_user_id(), array( $tipo, $texto ), 60 );
	wp_safe_redirect( $url );
	exit;
} );

function wdm_acao_criar( $id, $p ) {
	global $wpdb;
	$m = wdm_modelos()[ $p['modelo'] ?? '' ] ?? array( 'nome' => 'Nova campanha', 'assunto' => '', 'corpo' => '' );
	$wpdb->insert( wdm_t( 'campanhas' ), array( 'nome' => $m['nome'] . ' ' . wp_date( 'd/m/Y' ), 'assunto' => $m['assunto'], 'corpo' => $m['corpo'], 'publico' => '[]', 'aviso' => '', 'criado_em' => wdm_agora() ) );
	return array( 'success', 'Rascunho criado.', wdm_admin_url( 'wdm', array( 'id' => $wpdb->insert_id ) ) );
}

function wdm_acao_duplicar( $id ) {
	global $wpdb;
	$k = wdm_campanha( $id );
	if ( ! $k ) {
		return array( 'error', 'Campanha não encontrada.', wdm_admin_url() );
	}
	$wpdb->insert( wdm_t( 'campanhas' ), array( 'nome' => mb_substr( $k->nome, 0, 180 ) . ' (cópia)', 'assunto' => $k->assunto, 'previa' => $k->previa, 'corpo' => $k->corpo, 'publico' => $k->publico, 'aviso' => '', 'criado_em' => wdm_agora() ) );
	return array( 'success', 'Cópia criada como rascunho.', wdm_admin_url( 'wdm', array( 'id' => $wpdb->insert_id ) ) );
}

function wdm_acao_excluir_campanha( $id ) {
	global $wpdb;
	// Só rascunhos: apagar uma campanha enviada quebraria os links que já estão nos emails.
	$ok = $wpdb->delete( wdm_t( 'campanhas' ), array( 'id' => $id, 'status' => 'rascunho' ) );
	return $ok ? array( 'success', 'Rascunho excluído.', wdm_admin_url() ) : array( 'error', 'Só rascunhos podem ser excluídos.', wdm_admin_url() );
}

/** Salva e, conforme o botão usado, também testa, agenda ou envia. */
function wdm_acao_salvar( $id, $p ) {
	global $wpdb;
	$url = wdm_admin_url( 'wdm', array( 'id' => $id ) );
	$k   = wdm_campanha( $id );
	if ( ! $k || ! in_array( $k->status, array( 'rascunho', 'agendada' ), true ) ) {
		return array( 'error', 'Esta campanha não pode mais ser editada.', $url );
	}
	// A condição de status evita editar uma campanha que começou a sair neste instante.
	$mudou = $wpdb->update( wdm_t( 'campanhas' ), array(
		'nome'          => mb_substr( sanitize_text_field( $p['nome'] ?? '' ), 0, 190 ) ?: 'Sem nome',
		'assunto'       => mb_substr( sanitize_text_field( $p['assunto'] ?? '' ), 0, 250 ),
		'previa'        => mb_substr( sanitize_text_field( $p['previa'] ?? '' ), 0, 250 ),
		'corpo'         => wp_kses_post( $p['corpo'] ?? '' ),
		'publico'       => wp_json_encode( wdm_limpar_tags( (array) ( $p['tags'] ?? array() ) ) ),
		'status'        => 'rascunho',
		'agendada_para' => null,
	), array( 'id' => $id, 'status' => $k->status ) );
	if ( false === $mudou || 'rascunho' !== wdm_campanha( $id )->status ) {
		return array( 'error', 'Não foi possível salvar: o envio já começou.', $url );
	}

	switch ( $p['botao'] ?? '' ) {
		case 'teste':
			$para = wdm_normalizar_email( $p['teste_para'] ?? '' );
			if ( ! $para ) {
				return array( 'error', 'Rascunho salvo, mas o email de teste é inválido.', $url );
			}
			$pessoa           = wdm_contato_exemplo();
			$msg              = wdm_montar( wdm_campanha( $id ), $pessoa );
			$msg['assunto'] = '[TESTE] ' . $msg['assunto'];
			$r                = wdm_entregar( wdm_config( 'modo' ), $para, '', $msg );
			if ( ! $r['ok'] ) {
				return array( 'error', 'Rascunho salvo, mas o teste falhou. ' . $r['erro'], $url );
			}
			return 'brevo' === wdm_config( 'modo' ) ? array( 'success', "Teste enviado para $para.", $url ) : array( 'warning', 'Teste simulado: nenhum email saiu, porque o modo simulação está ligado.', $url );
		case 'agora':
		case 'agendar':
			$quando = wdm_agora();
			if ( 'agendar' === $p['botao'] ) {
				$d = date_create_immutable_from_format( 'Y-m-d\TH:i', (string) ( $p['quando'] ?? '' ), wp_timezone() );
				if ( ! $d || $d->getTimestamp() < time() ) {
					return array( 'error', 'Rascunho salvo. Para agendar, escolha uma data e hora no futuro.', $url );
				}
				$quando = gmdate( 'Y-m-d H:i:s', $d->getTimestamp() );
			}
			$r = wdm_agendar( $id, $quando );
			if ( true !== $r ) {
				return array( 'error', "Rascunho salvo. $r", $url );
			}
			if ( 'agora' === $p['botao'] ) {
				wdm_processar();
				return array( 'success', 'Envio iniciado. O restante da fila sai aos poucos, a cada minuto.', $url );
			}
			return array( 'success', 'Campanha agendada para ' . wdm_data( $quando ) . '.', $url );
	}
	return array( 'success', 'Rascunho salvo.', $url );
}

function wdm_acao_pausar( $id ) {
	global $wpdb;
	$wpdb->update( wdm_t( 'campanhas' ), array( 'status' => 'pausada', 'aviso' => 'Pausada por você.' ), array( 'id' => $id, 'status' => 'enviando' ) );
	return array( 'success', 'Campanha pausada.', wdm_admin_url( 'wdm', array( 'id' => $id ) ) );
}

function wdm_acao_retomar( $id ) {
	global $wpdb;
	$wpdb->update( wdm_t( 'campanhas' ), array( 'status' => 'enviando', 'aviso' => '' ), array( 'id' => $id, 'status' => 'pausada' ) );
	return array( 'success', 'Envio retomado.', wdm_admin_url( 'wdm', array( 'id' => $id ) ) );
}

function wdm_acao_processar( $id ) {
	$n = wdm_processar();
	return array( 'success', $n ? "$n emails processados agora." : 'Nada para enviar neste momento.', wdm_admin_url( 'wdm', array( 'id' => $id ) ) );
}

function wdm_acao_contato( $id, $p ) {
	global $wpdb;
	if ( ! $id ) {
		$aceite = ! empty( $p['aceite'] );
		list( $id, $r ) = wdm_salvar_contato( array( 'origem' => 'Cadastro manual' ) + $p, array( 'aceite' => $aceite, 'prova' => 'Cadastro manual: aceite confirmado por quem cadastrou.' ) );
		$erros = array( 'invalido' => 'Email inválido.', 'bloqueado' => 'Esta pessoa saiu da lista. Só ela pode voltar, cadastrando-se no site.' );
		if ( isset( $erros[ $r ] ) ) {
			return array( 'error', $erros[ $r ], wdm_admin_url( 'wdm-contatos' ) );
		}
		return array( 'success', 'novo' === $r ? 'Contato cadastrado.' : 'Este email já existia; completei os dados que faltavam.', wdm_admin_url( 'wdm-contatos', array( 'id' => $id ) ) );
	}
	$url = wdm_admin_url( 'wdm-contatos', array( 'id' => $id ) );
	$wpdb->update( wdm_t( 'contatos' ), array(
		'nome'     => mb_substr( sanitize_text_field( $p['nome'] ?? '' ), 0, 190 ),
		'empresa'  => mb_substr( sanitize_text_field( $p['empresa'] ?? '' ), 0, 190 ),
		'telefone' => mb_substr( sanitize_text_field( $p['telefone'] ?? '' ), 0, 60 ),
	), array( 'id' => $id ) );
	$wpdb->delete( wdm_t( 'tags' ), array( 'contato_id' => $id ) );
	wdm_adicionar_tags( $id, $p['tags'] ?? '' );
	return array( 'success', 'Contato salvo.', $url );
}

function wdm_acao_descadastrar( $id ) {
	wdm_bloquear_contato( $id, 'descadastrado', 'Pelo painel' );
	return array( 'success', 'Contato descadastrado.', wdm_admin_url( 'wdm-contatos', array( 'id' => $id ) ) );
}

function wdm_acao_excluir_contato( $id ) {
	wdm_excluir_contato( $id );
	return array( 'success', 'Contato e dados pessoais excluídos.', wdm_admin_url( 'wdm-contatos' ) );
}

function wdm_acao_importar( $id, $p ) {
	$url  = wdm_admin_url( 'wdm-importar' );
	$tipo = 'bloquear' === ( $p['tipo'] ?? '' ) ? 'bloquear' : 'aceite';
	if ( 'aceite' === $tipo && empty( $p['confirmo'] ) ) {
		return array( 'error', 'Confirme que as pessoas da planilha aceitaram receber emails.', $url );
	}
	$arq = $_FILES['arquivo'] ?? array();
	if ( empty( $arq['tmp_name'] ) || ! is_uploaded_file( $arq['tmp_name'] ) || $arq['size'] > 5 * MB_IN_BYTES ) {
		return array( 'error', 'Escolha um arquivo CSV de até 5 MB.', $url );
	}
	$conteudo = (string) file_get_contents( $arq['tmp_name'] );
	if ( 0 === strpos( $conteudo, "PK\x03\x04" ) ) {
		return array( 'error', 'Este arquivo é do Excel (.xlsx). No Excel ou Google Planilhas, salve como CSV e envie de novo.', $url );
	}
	$linhas = wdm_ler_csv( $conteudo );
	if ( is_wp_error( $linhas ) ) {
		return array( 'error', $linhas->get_error_message(), $url );
	}
	$n = wdm_importar( $linhas, $tipo, $p['tags'] ?? '' );
	if ( 'bloquear' === $tipo ) {
		return array( 'success', sprintf( '%d endereços marcados como descadastrados; %d já estavam bloqueados; %d inválidos.', $n['novo'] + $n['atualizado'], $n['bloqueado'], $n['invalido'] ), $url );
	}
	return array( 'success', sprintf( '%d novos, %d já existiam, %d não entraram porque saíram da lista, %d com email inválido.', $n['novo'], $n['atualizado'], $n['bloqueado'], $n['invalido'] ), $url );
}

/** Aceites que o formulário já registrava antes deste plugin (snippet "WD LGPD - opt-in"). */
function wdm_acao_trazer_aceites() {
	$n = array( 'novo' => 0, 'atualizado' => 0, 'bloqueado' => 0, 'invalido' => 0 );
	foreach ( (array) get_option( 'wd_lgpd_consent_log', array() ) as $l ) {
		list( , $r ) = wdm_salvar_contato(
			array( 'email' => $l['email'] ?? '', 'origem' => 'Formulário de contato', 'tags' => array( 'site' ) ),
			array( 'aceite' => true, 'em' => get_gmt_from_date( $l['data'] ?? '' ), 'prova' => 'Aceite registrado no site em ' . ( $l['data'] ?? '' ) . ': "' . ( $l['texto'] ?? '' ) . '"' )
		);
		$n[ $r ]++;
	}
	return array( 'success', sprintf( '%d novos, %d já existiam, %d não entraram porque saíram da lista.', $n['novo'], $n['atualizado'], $n['bloqueado'] ), wdm_admin_url( 'wdm-importar' ) );
}

function wdm_acao_config( $id, $p ) {
	$url  = wdm_admin_url( 'wdm-config' );
	$cfg  = get_option( 'wdm_config', array() );
	$novo = array(
		'modo'            => 'brevo' === ( $p['modo'] ?? '' ) ? 'brevo' : 'simulado',
		'ligar_site'      => empty( $p['ligar_site'] ) ? 0 : 1,
		'brevo_chave'     => trim( (string) ( $p['brevo_chave'] ?? '' ) ) ?: ( $cfg['brevo_chave'] ?? '' ), // Em branco mantém a atual.
		'remetente_nome'  => sanitize_text_field( $p['remetente_nome'] ?? '' ),
		'remetente_email' => wdm_normalizar_email( $p['remetente_email'] ?? '' ),
		'responder_para'  => wdm_normalizar_email( $p['responder_para'] ?? '' ),
		'limite_diario'   => max( 1, (int) ( $p['limite_diario'] ?? 280 ) ),
		'rodape'          => sanitize_text_field( $p['rodape'] ?? '' ),
	);
	if ( ! $novo['remetente_email'] || ! $novo['responder_para'] ) {
		return array( 'error', 'Nada foi salvo: confira os emails de remetente e de resposta.', $url );
	}
	update_option( 'wdm_config', $novo, false );
	if ( 'brevo' === $novo['modo'] && ! wdm_config( 'brevo_chave' ) ) {
		return array( 'warning', 'Configurações salvas, mas falta a chave da Brevo.', $url );
	}
	return array( 'success', 'Configurações salvas.', $url );
}

add_action( 'admin_post_wdm_previa', function () {
	$id = (int) ( $_GET['id'] ?? 0 );
	if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', "wdm_previa_$id" ) ) {
		wp_die( 'Sem permissão.', 403 );
	}
	$k = wdm_campanha( $id );
	header( 'Content-Type: text/html; charset=utf-8' );
	header( "Content-Security-Policy: script-src 'none'" );
	echo $k ? wdm_montar( $k, wdm_contato_exemplo() )['html'] : ''; // phpcs:ignore
	exit;
} );

add_action( 'admin_post_wdm_exportar', function () {
	if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'wdm_exportar' ) ) {
		wp_die( 'Sem permissão.', 403 );
	}
	global $wpdb;
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="contatos-' . wp_date( 'Y-m-d' ) . '.csv"' );
	$s = fopen( 'php://output', 'w' );
	fwrite( $s, "\xEF\xBB\xBF" );
	fputcsv( $s, array( 'email', 'nome', 'empresa', 'telefone', 'status', 'origem', 'tags', 'aceite em', 'cadastro em' ), ';', '"', '' );
	foreach ( $wpdb->get_results( 'SELECT * FROM ' . wdm_t( 'contatos' ) . ' ORDER BY id' ) as $c ) {
		fputcsv( $s, array_map( 'wdm_celula_segura', array( $c->email, $c->nome, $c->empresa, $c->telefone, wdm_status_contato()[ $c->status ] ?? $c->status, $c->origem, implode( ', ', wdm_tags_do_contato( $c->id ) ), $c->consentimento_em ? wdm_data( $c->consentimento_em ) : '', wdm_data( $c->criado_em ) ) ), ';', '"', '' );
	}
	exit;
} );

/** Impede que um nome como "=CMD()" vire fórmula ao abrir no Excel. */
function wdm_celula_segura( $v ) {
	return preg_match( '/^[=+\-@\t\r]/', $v ) && ! preg_match( '/^\+?[\d\s().-]+$/', $v ) ? "'$v" : $v;
}

function wdm_contato_exemplo() {
	return (object) array( 'id' => 0, 'nome' => 'Maria Exemplo', 'empresa' => 'Empresa Exemplo', 'email' => 'maria@exemplo.com.br' );
}

/* ---------- Telas ---------- */

function wdm_tela_campanhas() {
	global $wpdb;
	if ( ! empty( $_GET['id'] ) ) {
		$k = wdm_campanha( (int) $_GET['id'] );
		if ( $k ) {
			in_array( $k->status, array( 'rascunho', 'agendada' ), true ) ? wdm_tela_editar( $k ) : wdm_tela_relatorio( $k );
			return;
		}
	}
	wdm_topo( 'Campanhas' );
	$ativos = wdm_contar_publico( array() );
	echo '<div class="wdm-cartoes"><div class="wdm-cartao"><b>' . (int) $ativos . '</b><span>contatos ativos</span></div></div>';
	echo '<h2>Nova campanha</h2><div class="wdm-acoes">';
	foreach ( wdm_modelos() + array( '' => array( 'nome' => 'Em branco' ) ) as $chave => $m ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wdm_campos_acao( 'criar' );
		echo '<button class="button" name="modelo" value="' . esc_attr( $chave ) . '">' . esc_html( $m['nome'] ) . '</button></form>';
	}
	echo '</div><h2>Suas campanhas</h2><table class="widefat striped"><thead><tr><th>Campanha</th><th>Situação</th><th>Data</th><th>Enviados</th><th>Cliques</th><th>Descadastros</th></tr></thead><tbody>';
	$lista = $wpdb->get_results( 'SELECT * FROM ' . wdm_t( 'campanhas' ) . ' ORDER BY id DESC LIMIT 200' );
	foreach ( $lista as $k ) {
		$r = wdm_resultados( $k->id );
		echo '<tr><td><a href="' . esc_url( wdm_admin_url( 'wdm', array( 'id' => $k->id ) ) ) . '"><strong>' . esc_html( $k->nome ) . '</strong></a><br>' . esc_html( $k->assunto ) . '</td><td>' . esc_html( wdm_status_campanha()[ $k->status ] . ( 'simulado' === $k->modo && 'rascunho' !== $k->status ? ' (simulação)' : '' ) ) . '</td><td>' . esc_html( wdm_data( $k->iniciada_em ?: $k->agendada_para ) ) . '</td><td>' . (int) $r->enviados . '</td><td>' . (int) $r->clicados . '</td><td>' . (int) $r->descadastros . '</td></tr>';
	}
	if ( ! $lista ) {
		echo '<tr><td colspan="6">Nenhuma campanha ainda. Escolha um modelo acima para começar.</td></tr>';
	}
	echo '</tbody></table></div>';
}

function wdm_tela_editar( $k ) {
	$escolhidas = (array) json_decode( $k->publico, true );
	wdm_topo( 'Editar campanha' );
	if ( 'agendada' === $k->status ) {
		echo '<div class="notice notice-info"><p>Agendada para <strong>' . esc_html( wdm_data( $k->agendada_para ) ) . '</strong>. Salvar o rascunho cancela o agendamento.</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wdm_campos_acao( 'salvar', $k->id );
	echo '<table class="form-table"><tr><th><label for="wdm-nome">Nome interno</label></th><td><input class="regular-text" id="wdm-nome" name="nome" value="' . esc_attr( $k->nome ) . '"></td></tr>'
		. '<tr><th><label for="wdm-assunto">Assunto</label></th><td><input class="large-text" id="wdm-assunto" name="assunto" maxlength="250" value="' . esc_attr( $k->assunto ) . '"></td></tr>'
		. '<tr><th><label for="wdm-previa">Texto de prévia</label></th><td><input class="large-text" id="wdm-previa" name="previa" maxlength="250" value="' . esc_attr( $k->previa ) . '"><p class="description">Aparece ao lado do assunto na caixa de entrada.</p></td></tr>'
		. '<tr><th>Público</th><td class="wdm-tags">';
	$tags = wdm_todas_tags();
	foreach ( $tags as $t ) {
		echo '<label><input type="checkbox" name="tags[]" value="' . esc_attr( $t->tag ) . '"' . checked( in_array( $t->tag, $escolhidas, true ), true, false ) . '> ' . esc_html( $t->tag ) . ' (' . (int) $t->ativos . ')</label>';
	}
	echo '<p class="description">Sem nenhuma tag marcada, vai para todos os ' . (int) wdm_contar_publico( array() ) . ' contatos ativos. Com tags, vai para quem tem pelo menos uma delas. Público salvo agora: <strong>' . (int) wdm_contar_publico( $escolhidas ) . '</strong>.</p></td></tr></table>';
	wp_editor( $k->corpo, 'wdmcorpo', array( 'textarea_name' => 'corpo', 'textarea_rows' => 16 ) );
	echo '<p class="description">Personalize com <code>{{primeiro_nome|tudo bem?}}</code>, <code>{{nome}}</code> ou <code>{{empresa}}</code>. O texto depois da barra aparece quando o dado está vazio.<br>Botão: <code>[botao url="https://..."]Texto[/botao]</code>. O logo e o link de descadastro entram sozinhos.</p>';
	$confirma = 'brevo' === wdm_config( 'modo' ) ? 'Enviar esta campanha agora, para valer? Depois de sair, um email não pode ser desfeito.' : 'Simular o envio desta campanha? Nenhum email vai sair.';
	echo '<div class="wdm-acoes"><button class="button button-primary" name="botao" value="salvar">Salvar rascunho</button></div>'
		. '<div class="wdm-caixa"><h2>Testar</h2><label for="wdm-teste">Enviar teste para</label> <input type="email" id="wdm-teste" name="teste_para" value="' . esc_attr( wp_get_current_user()->user_email ) . '"> <button class="button" name="botao" value="teste">Salvar e testar</button>'
		. '<h2>Enviar</h2><div class="wdm-acoes"><label for="wdm-quando">Agendar para</label> <input type="datetime-local" id="wdm-quando" name="quando" value="' . esc_attr( $k->agendada_para ? wp_date( 'Y-m-d\TH:i', strtotime( $k->agendada_para . ' UTC' ) ) : '' ) . '"> <button class="button" name="botao" value="agendar">Agendar</button> <button class="button button-primary" name="botao" value="agora" onclick="return confirm(\'' . esc_js( $confirma ) . '\')">Enviar agora</button></div><p class="description">Horário de ' . esc_html( wp_timezone_string() ) . '.</p></div></form>';
	wdm_previa( $k );
	echo '<p>';
	wdm_botao( 'excluir_campanha', $k->id, 'Excluir rascunho', 'Excluir este rascunho?', 'button-link-delete' );
	echo '</p></div>';
}

function wdm_previa( $k ) {
	echo '<h2>Prévia da versão salva</h2><iframe class="wdm-previa" sandbox="" title="Prévia do email" src="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wdm_previa&id=' . $k->id ), "wdm_previa_{$k->id}" ) ) . '"></iframe>';
}

function wdm_tela_relatorio( $k ) {
	global $wpdb;
	$r   = wdm_resultados( $k->id );
	$sim = 'brevo' !== $k->modo;
	$pct = function ( $n ) use ( $r ) {
		return $r->enviados ? ' (' . number_format_i18n( 100 * $n / $r->enviados, 1 ) . '%)' : '';
	};
	wdm_topo( $k->nome );
	echo '<p><strong>' . esc_html( wdm_status_campanha()[ $k->status ] ) . '</strong>' . ( $sim ? ' · simulação, nenhum email saiu' : '' ) . ' · Assunto: ' . esc_html( $k->assunto ) . ' · Início: ' . esc_html( wdm_data( $k->iniciada_em ) ) . '</p>';
	if ( $k->aviso ) {
		echo '<div class="notice notice-error inline"><p>' . esc_html( $k->aviso ) . '</p></div>';
	}
	if ( 'enviando' === $k->status && ! $sim && $r->fila && ! wdm_saldo_diario() ) {
		echo '<div class="notice notice-info inline"><p>O limite diário foi atingido. O restante sai sozinho conforme o limite for liberado, em até 24 horas.</p></div>';
	}
	echo '<div class="wdm-cartoes">';
	foreach ( array(
		array( $r->total, 'destinatários' ),
		array( $r->fila, 'na fila' ),
		array( $r->enviados, $sim ? 'simulados' : 'enviados' ),
		array( $r->entregues, 'entregues' . $pct( $r->entregues ) ),
		array( $r->abertos, 'aberturas*' . $pct( $r->abertos ) ),
		array( $r->clicados, 'clicaram' . $pct( $r->clicados ) ),
		array( $r->descadastros, 'saíram' . $pct( $r->descadastros ) ),
		array( $r->erros, 'erros' ),
	) as $c ) {
		echo '<div class="wdm-cartao"><b>' . (int) $c[0] . '</b><span>' . esc_html( $c[1] ) . '</span></div>';
	}
	echo '</div><p class="description">* Aberturas são uma estimativa: alguns leitores, como o Apple Mail, abrem os emails sozinhos. Entregues dependem do aviso automático da Brevo.</p><div class="wdm-acoes">';
	if ( 'enviando' === $k->status ) {
		wdm_botao( 'processar', $k->id, 'Enviar próximo lote agora' );
		wdm_botao( 'pausar', $k->id, 'Pausar' );
	} elseif ( 'pausada' === $k->status ) {
		wdm_botao( 'retomar', $k->id, 'Retomar envio', 'Retomar o envio?', 'button button-primary' );
	}
	wdm_botao( 'duplicar', $k->id, 'Duplicar' );
	echo '</div>';
	$links = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wdm_t( 'links' ) . ' WHERE campanha_id=%d ORDER BY cliques DESC', $k->id ) );
	if ( $links ) {
		echo '<h2>Links</h2><table class="widefat striped"><thead><tr><th>Endereço</th><th>Cliques (total)</th></tr></thead><tbody>';
		foreach ( $links as $l ) {
			echo '<tr><td>' . esc_html( $l->url ) . '</td><td>' . (int) $l->cliques . '</td></tr>';
		}
		echo '</tbody></table>';
	}
	$erros = $wpdb->get_results( $wpdb->prepare( 'SELECT e.erro, c.email FROM ' . wdm_t( 'envios' ) . ' e LEFT JOIN ' . wdm_t( 'contatos' ) . " c ON c.id=e.contato_id WHERE e.campanha_id=%d AND e.status IN ('erro','rejeitado') LIMIT 200", $k->id ) );
	if ( $erros ) {
		echo '<h2>Erros</h2><table class="widefat striped"><thead><tr><th>Email</th><th>Motivo</th></tr></thead><tbody>';
		foreach ( $erros as $e ) {
			echo '<tr><td>' . esc_html( $e->email ?: 'contato excluído' ) . '</td><td>' . esc_html( $e->erro ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
	wdm_previa( $k );
	echo '</div>';
}

function wdm_formulario_contato( $c = null ) {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wdm_campos_acao( 'contato', $c->id ?? 0 );
	echo '<table class="form-table"><tr><th><label for="wdm-email">Email</label></th><td>' . ( $c ? esc_html( $c->email ) : '<input class="regular-text" type="email" id="wdm-email" name="email" required>' ) . '</td></tr>';
	foreach ( array( 'nome' => 'Nome', 'empresa' => 'Empresa', 'telefone' => 'Telefone' ) as $campo => $rotulo ) {
		echo '<tr><th><label for="wdm-' . esc_attr( $campo ) . '">' . esc_html( $rotulo ) . '</label></th><td><input class="regular-text" id="wdm-' . esc_attr( $campo ) . '" name="' . esc_attr( $campo ) . '" value="' . esc_attr( $c->$campo ?? '' ) . '"></td></tr>';
	}
	echo '<tr><th><label for="wdm-tags">Tags</label></th><td><input class="regular-text" id="wdm-tags" name="tags" value="' . esc_attr( $c ? implode( ', ', wdm_tags_do_contato( $c->id ) ) : '' ) . '"><p class="description">Separe por vírgula.</p></td></tr>';
	if ( ! $c ) {
		echo '<tr><th>Aceite</th><td><label><input type="checkbox" name="aceite" value="1"> Esta pessoa aceitou receber emails da Work Digital</label></td></tr>';
	}
	echo '</table><button class="button button-primary">Salvar contato</button></form>';
}

function wdm_tela_contatos() {
	global $wpdb;
	$status = wdm_status_contato();
	$c      = ! empty( $_GET['id'] ) ? wdm_contato( (int) $_GET['id'] ) : null;
	if ( $c ) {
		wdm_topo( $c->nome ?: $c->email );
		echo '<p>Situação: <strong>' . esc_html( $status[ $c->status ] ) . '</strong> · Origem: ' . esc_html( $c->origem ) . ' · Aceite em: ' . esc_html( wdm_data( $c->consentimento_em ) ) . '</p>';
		wdm_formulario_contato( $c );
		echo '<h2>Histórico</h2><table class="widefat striped"><tbody>';
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wdm_t( 'historico' ) . ' WHERE contato_id=%d ORDER BY id DESC', $c->id ) ) as $h ) {
			echo '<tr><td>' . esc_html( wdm_data( $h->criado_em ) ) . '</td><td>' . esc_html( $status[ $h->tipo ] ?? ucfirst( $h->tipo ) ) . '</td><td>' . esc_html( $h->detalhe ) . '</td></tr>';
		}
		echo '</tbody></table><div class="wdm-acoes">';
		if ( in_array( $c->status, array( 'ativo', 'sem_consentimento' ), true ) ) {
			wdm_botao( 'descadastrar', $c->id, 'Descadastrar', 'Descadastrar este contato? Só a própria pessoa poderá voltar, pelo site.' );
		}
		wdm_botao( 'excluir_contato', $c->id, 'Excluir contato e dados', 'Excluir este contato e todos os dados dele? Não dá para desfazer.', 'button-link-delete' );
		echo '</div></div>';
		return;
	}
	if ( isset( $_GET['novo'] ) ) {
		wdm_topo( 'Novo contato' );
		wdm_formulario_contato();
		echo '</div>';
		return;
	}

	$busca = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
	$fs    = sanitize_key( $_GET['situacao'] ?? '' );
	$ft    = sanitize_text_field( wp_unslash( $_GET['tag'] ?? '' ) );
	$pag   = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
	$onde  = '1=1';
	if ( $busca ) {
		$b     = '%' . $wpdb->esc_like( $busca ) . '%';
		$onde .= $wpdb->prepare( ' AND (c.email LIKE %s OR c.nome LIKE %s OR c.empresa LIKE %s)', $b, $b, $b );
	}
	if ( isset( $status[ $fs ] ) ) {
		$onde .= $wpdb->prepare( ' AND c.status=%s', $fs );
	}
	if ( $ft ) {
		$onde .= $wpdb->prepare( ' AND c.id IN (SELECT contato_id FROM ' . wdm_t( 'tags' ) . ' WHERE tag=%s)', $ft );
	}
	$t     = wdm_t( 'contatos' );
	$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t c WHERE $onde" );
	$lista = $wpdb->get_results( "SELECT c.*, (SELECT GROUP_CONCAT(tag ORDER BY tag SEPARATOR ', ') FROM " . wdm_t( 'tags' ) . " WHERE contato_id=c.id) tags FROM $t c WHERE $onde ORDER BY c.id DESC LIMIT 50 OFFSET " . ( ( $pag - 1 ) * 50 ) );
	$cont  = $wpdb->get_results( "SELECT status, COUNT(*) n FROM $t GROUP BY status", OBJECT_K );

	wdm_topo( 'Contatos', '<a class="page-title-action" href="' . esc_url( wdm_admin_url( 'wdm-contatos', array( 'novo' => 1 ) ) ) . '">Novo contato</a> <a class="page-title-action" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wdm_exportar' ), 'wdm_exportar' ) ) . '">Exportar CSV</a>' );
	echo '<div class="wdm-cartoes">';
	foreach ( $status as $s => $rotulo ) {
		echo '<div class="wdm-cartao"><b>' . (int) ( $cont[ $s ]->n ?? 0 ) . '</b><span>' . esc_html( $rotulo ) . '</span></div>';
	}
	echo '</div><p class="description">Só contatos ativos recebem campanhas. "Sem aceite" são pessoas que usaram o formulário de contato e não marcaram a caixinha para receber novidades.</p><form method="get" class="wdm-acoes"><input type="hidden" name="page" value="wdm-contatos"><input type="search" name="s" aria-label="Buscar contato" placeholder="Nome, email ou empresa" value="' . esc_attr( $busca ) . '"><select name="situacao" aria-label="Situação"><option value="">Todas as situações</option>';
	foreach ( $status as $s => $rotulo ) {
		echo '<option value="' . esc_attr( $s ) . '"' . selected( $fs, $s, false ) . '>' . esc_html( $rotulo ) . '</option>';
	}
	echo '</select><select name="tag" aria-label="Tag"><option value="">Todas as tags</option>';
	foreach ( wdm_todas_tags() as $tg ) {
		echo '<option' . selected( $ft, $tg->tag, false ) . '>' . esc_html( $tg->tag ) . '</option>';
	}
	echo '</select><button class="button">Filtrar</button></form><table class="widefat striped"><thead><tr><th>Contato</th><th>Empresa</th><th>Situação</th><th>Tags</th><th>Origem</th><th>Cadastro</th></tr></thead><tbody>';
	foreach ( $lista as $c ) {
		echo '<tr><td><a href="' . esc_url( wdm_admin_url( 'wdm-contatos', array( 'id' => $c->id ) ) ) . '"><strong>' . esc_html( $c->nome ?: $c->email ) . '</strong></a><br>' . esc_html( $c->email ) . '</td><td>' . esc_html( $c->empresa ) . '</td><td>' . esc_html( $status[ $c->status ] ) . '</td><td>' . esc_html( (string) $c->tags ) . '</td><td>' . esc_html( $c->origem ) . '</td><td>' . esc_html( wdm_data( $c->criado_em ) ) . '</td></tr>';
	}
	if ( ! $lista ) {
		echo '<tr><td colspan="6">Nenhum contato encontrado.</td></tr>';
	}
	echo '</tbody></table><div class="tablenav"><div class="tablenav-pages">' . (int) $total . ' contatos ' . wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $pag, 'total' => (int) ceil( $total / 50 ) ) ) ) . '</div></div></div>';
}

function wdm_tela_importar() {
	wdm_topo( 'Importar contatos' );
	echo '<form class="wdm-caixa" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wdm_campos_acao( 'importar' );
	echo '<h2>Planilha CSV</h2><p>A primeira linha precisa ter os nomes das colunas. Obrigatória: <strong>email</strong>. Opcionais: nome, empresa, telefone, tags.</p>'
		. '<p><label for="wdm-arq">Arquivo</label><br><input type="file" id="wdm-arq" name="arquivo" accept=".csv,text/csv" required></p>'
		. '<fieldset><legend><strong>Quem está nesta planilha?</strong></legend><p><label><input type="radio" name="tipo" value="aceite" checked> Pessoas que aceitaram receber emails</label><br><label><input type="radio" name="tipo" value="bloquear"> Pessoas que já se descadastraram em outra ferramenta (nunca enviar)</label></p></fieldset>'
		. '<p><label for="wdm-imp-tags">Tags para todos (opcional)</label><br><input class="regular-text" id="wdm-imp-tags" name="tags" placeholder="clientes, rd station"></p>'
		. '<p><label><input type="checkbox" name="confirmo" value="1"> Confirmo que essas pessoas aceitaram receber emails da Work Digital</label></p><button class="button button-primary">Importar</button></form>';
	$n = count( (array) get_option( 'wd_lgpd_consent_log', array() ) );
	if ( $n ) {
		echo '<div class="wdm-caixa"><h2>Aceites já registrados no site</h2><p>O formulário de contato já guardou ' . (int) $n . ' aceites antes deste sistema. Importe antes os descadastrados da RD Station, para ninguém que saiu voltar à lista.</p>';
		wdm_botao( 'trazer_aceites', 0, 'Trazer para o mailing' );
		echo '</div>';
	}
	echo '</div>';
}

function wdm_tela_config() {
	$c     = wdm_config();
	$fixa  = defined( 'WDM_BREVO_CHAVE' ) && WDM_BREVO_CHAVE;
	$tick  = (int) get_option( 'wdm_ultimo_tick' );
	$campo = function ( $nome, $rotulo, $tipo = 'text', $ajuda = '' ) use ( $c ) {
		echo '<tr><th><label for="wdm-' . esc_attr( $nome ) . '">' . esc_html( $rotulo ) . '</label></th><td><input class="regular-text" type="' . esc_attr( $tipo ) . '" id="wdm-' . esc_attr( $nome ) . '" name="' . esc_attr( $nome ) . '" value="' . esc_attr( $c[ $nome ] ) . '">' . ( $ajuda ? '<p class="description">' . esc_html( $ajuda ) . '</p>' : '' ) . '</td></tr>';
	};
	wdm_topo( 'Configurações' );
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wdm_campos_acao( 'config' );
	echo '<table class="form-table"><tr><th>Modo</th><td><label><input type="radio" name="modo" value="simulado"' . checked( $c['modo'], 'simulado', false ) . '> Simulação (nenhum email sai)</label><br><label><input type="radio" name="modo" value="brevo"' . checked( $c['modo'], 'brevo', false ) . '> Envio real pela Brevo</label></td></tr>'
		. '<tr><th>Formulário do site</th><td><label><input type="checkbox" name="ligar_site" value="1"' . checked( $c['ligar_site'], 1, false ) . '> Colocar no mailing quem preencher o formulário de contato</label><p class="description">Desligado, nada do formulário entra aqui. Só recebe campanhas quem marcar a caixinha de aceite.</p></td></tr>'
		. '<tr><th><label for="wdm-chave">Chave da API da Brevo</label></th><td><input class="regular-text" type="password" id="wdm-chave" name="brevo_chave" autocomplete="new-password" placeholder="' . ( $c['brevo_chave'] ? 'Já configurada. Em branco, mantém a atual.' : '' ) . '"' . ( $fixa ? ' disabled' : '' ) . '><p class="description">' . ( $fixa ? 'Definida no wp-config.php.' : 'Mais seguro: definir WDM_BREVO_CHAVE no wp-config.php.' ) . '</p></td></tr>';
	$campo( 'remetente_nome', 'Nome do remetente' );
	$campo( 'remetente_email', 'Email do remetente', 'email', 'O domínio precisa estar autenticado na Brevo.' );
	$campo( 'responder_para', 'Respostas vão para', 'email' );
	$campo( 'limite_diario', 'Limite em 24 horas', 'number', 'Ajuste ao limite do seu plano, com uma folga. O que passar sai depois, sozinho.' );
	$campo( 'rodape', 'Rodapé dos emails' );
	echo '</table><button class="button button-primary">Salvar configurações</button></form>';
	echo '<div class="wdm-caixa"><h2>Aviso automático da Brevo</h2><p>Cadastre este endereço como webhook transacional na Brevo para receber entregas, erros e reclamações. Ele contém um código secreto: não compartilhe.</p><p><input class="large-text code" readonly aria-label="Endereço do webhook" value="' . esc_attr( add_query_arg( 'token', get_option( 'wdm_token_webhook' ), rest_url( 'wd-mailing/v1/brevo' ) ) ) . '"></p>'
		. '<h2>Fila de envio</h2><p>Última execução: <strong>' . esc_html( $tick ? wp_date( 'd/m/Y H:i', $tick ) : 'ainda não rodou' ) . '</strong>. ' . ( time() - $tick > 900 ? 'Se este horário ficar parado, peça à hospedagem um cron a cada minuto para <code>' . esc_html( site_url( 'wp-cron.php?doing_wp_cron' ) ) . '</code>.' : 'Funcionando.' ) . '</p>'
		. '<h2>Formulário de newsletter</h2><p>Use <code>[wd_newsletter]</code> em qualquer página ou artigo.</p></div></div>';
}
