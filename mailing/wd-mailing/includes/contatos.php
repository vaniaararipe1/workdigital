<?php
/** Contatos, tags, consentimento e privacidade. */
defined( 'ABSPATH' ) || exit;

/** Só o status "ativo" recebe campanhas. */
function wdm_status_contato() {
	return array(
		'ativo'             => 'Ativo',
		'sem_consentimento' => 'Sem aceite',
		'descadastrado'     => 'Descadastrado',
		'invalido'          => 'Email inválido',
		'reclamou'          => 'Marcou como spam',
	);
}

function wdm_normalizar_email( $email ) {
	$email = strtolower( sanitize_email( trim( (string) $email ) ) );
	return is_email( $email ) && strlen( $email ) <= 190 ? $email : '';
}

function wdm_hash_email( $email ) {
	return hash( 'sha256', strtolower( trim( $email ) ) );
}

function wdm_limpar_tags( $tags ) {
	if ( ! is_array( $tags ) ) {
		$tags = preg_split( '/[,;|]/', (string) $tags );
	}
	$ok = array();
	foreach ( $tags as $t ) {
		$t = mb_substr( mb_strtolower( trim( sanitize_text_field( $t ) ) ), 0, 60 );
		if ( '' !== $t ) {
			$ok[ $t ] = $t;
		}
	}
	return array_values( $ok );
}

function wdm_contato( $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wdm_t( 'contatos' ) . ' WHERE id=%d', $id ) );
}

function wdm_tags_do_contato( $id ) {
	global $wpdb;
	return $wpdb->get_col( $wpdb->prepare( 'SELECT tag FROM ' . wdm_t( 'tags' ) . ' WHERE contato_id=%d ORDER BY tag', $id ) );
}

function wdm_todas_tags() {
	global $wpdb;
	return $wpdb->get_results( 'SELECT t.tag, SUM(c.status="ativo") AS ativos FROM ' . wdm_t( 'tags' ) . ' t JOIN ' . wdm_t( 'contatos' ) . ' c ON c.id=t.contato_id GROUP BY t.tag ORDER BY t.tag' );
}

function wdm_historico( $contato_id, $tipo, $detalhe = '' ) {
	global $wpdb;
	$wpdb->insert( wdm_t( 'historico' ), array( 'contato_id' => $contato_id, 'tipo' => $tipo, 'detalhe' => $detalhe, 'criado_em' => wdm_agora() ) );
}

/**
 * Cria ou completa um contato.
 *
 * $opcoes:
 *   aceite   bool    a pessoa aceitou receber emails
 *   proprio  bool    o aceite veio da própria pessoa, agora, no site. Só isso reativa quem tinha saído.
 *   prova    string  texto aceito / de onde veio o aceite
 *   em       string  data UTC do aceite
 *
 * @return array{0:int,1:string} [id, novo|atualizado|bloqueado|invalido]
 */
function wdm_salvar_contato( array $dados, array $opcoes = array() ) {
	global $wpdb;
	$aceite  = ! empty( $opcoes['aceite'] );
	$proprio = $aceite && ! empty( $opcoes['proprio'] );
	$email   = wdm_normalizar_email( $dados['email'] ?? '' );
	if ( ! $email ) {
		return array( 0, 'invalido' );
	}
	$campos = array();
	foreach ( array( 'nome' => 190, 'empresa' => 190, 'telefone' => 60, 'origem' => 190 ) as $k => $max ) {
		$campos[ $k ] = mb_substr( sanitize_text_field( $dados[ $k ] ?? '' ), 0, $max );
	}
	$t        = wdm_t( 'contatos' );
	$hash     = wdm_hash_email( $email );
	$bloqueio = $wpdb->get_var( $wpdb->prepare( 'SELECT motivo FROM ' . wdm_t( 'bloqueios' ) . ' WHERE hash=%s', $hash ) );
	if ( $bloqueio && ( ! $proprio || 'reclamou' === $bloqueio ) ) {
		return array( 0, 'bloqueado' );
	}

	// INSERT IGNORE: dois cadastros simultâneos do mesmo email não podem gerar erro.
	$novo = 1 === (int) $wpdb->query( $wpdb->prepare(
		"INSERT IGNORE INTO $t (email,nome,empresa,telefone,origem,status,criado_em) VALUES (%s,%s,%s,%s,%s,'sem_consentimento',%s)",
		$email, $campos['nome'], $campos['empresa'], $campos['telefone'], $campos['origem'], wdm_agora()
	) );
	$atual = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE email=%s", $email ) );
	if ( ! $atual ) {
		return array( 0, 'invalido' );
	}
	$id     = (int) $atual->id;
	$mudar  = array();
	if ( ! $novo ) {
		// Só completa o que está vazio: um formulário público não sobrescreve dados existentes.
		foreach ( array( 'nome', 'empresa', 'telefone' ) as $k ) {
			if ( '' === $atual->$k && '' !== $campos[ $k ] ) {
				$mudar[ $k ] = $campos[ $k ];
			}
		}
	}
	$pode_ativar = 'sem_consentimento' === $atual->status || ( $proprio && in_array( $atual->status, array( 'descadastrado', 'invalido' ), true ) );
	if ( $aceite && $pode_ativar ) {
		$mudar['status']           = 'ativo';
		$mudar['consentimento_em'] = $opcoes['em'] ?? wdm_agora();
	}
	if ( $mudar ) {
		$wpdb->update( $t, $mudar, array( 'id' => $id ) );
	}
	if ( $aceite && ( $pode_ativar || $proprio ) ) {
		wdm_historico( $id, 'consentimento', $opcoes['prova'] ?? '' );
		$wpdb->delete( wdm_t( 'bloqueios' ), array( 'hash' => $hash ) );
	}
	wdm_adicionar_tags( $id, $dados['tags'] ?? array() );

	$impedido = $aceite && ! $pode_ativar && 'ativo' !== $atual->status;
	return array( $id, $impedido ? 'bloqueado' : ( $novo ? 'novo' : 'atualizado' ) );
}

function wdm_adicionar_tags( $id, $tags ) {
	global $wpdb;
	foreach ( wdm_limpar_tags( $tags ) as $tag ) {
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . wdm_t( 'tags' ) . ' (contato_id,tag) VALUES (%d,%s)', $id, $tag ) );
	}
}

/** Descadastro, email inválido ou reclamação. */
function wdm_bloquear_contato( $id, $status, $detalhe = '' ) {
	global $wpdb;
	$c = wdm_contato( $id );
	// Uma reclamação nunca é rebaixada para um motivo mais leve.
	if ( ! $c || $c->status === $status || 'reclamou' === $c->status ) {
		return;
	}
	$wpdb->update( wdm_t( 'contatos' ), array( 'status' => $status ), array( 'id' => $id ) );
	wdm_historico( $id, $status, $detalhe );
}

/** Apaga os dados pessoais. De quem saiu da lista fica só um código irreversível, para não ser reimportado por engano. */
function wdm_excluir_contato( $id ) {
	global $wpdb;
	$c = wdm_contato( $id );
	if ( ! $c ) {
		return false;
	}
	if ( in_array( $c->status, array( 'descadastrado', 'invalido', 'reclamou' ), true ) ) {
		$wpdb->replace( wdm_t( 'bloqueios' ), array( 'hash' => wdm_hash_email( $c->email ), 'motivo' => $c->status, 'criado_em' => wdm_agora() ) );
	}
	$wpdb->delete( wdm_t( 'tags' ), array( 'contato_id' => $id ) );
	$wpdb->delete( wdm_t( 'historico' ), array( 'contato_id' => $id ) );
	$wpdb->delete( wdm_t( 'envios' ), array( 'contato_id' => $id, 'status' => 'pendente' ) );
	$wpdb->delete( wdm_t( 'contatos' ), array( 'id' => $id ) );
	return true;
}

/** Lê um CSV (Excel, Google Planilhas, RD Station). Devolve lista de linhas ou WP_Error. */
function wdm_ler_csv( $conteudo ) {
	$conteudo = preg_replace( '/^\xEF\xBB\xBF/', '', $conteudo );
	if ( ! mb_check_encoding( $conteudo, 'UTF-8' ) ) {
		$conteudo = mb_convert_encoding( $conteudo, 'UTF-8', 'Windows-1252' );
	}
	$primeira = strtok( $conteudo, "\r\n" );
	$sep      = ',';
	foreach ( array( ';', "\t" ) as $s ) {
		if ( substr_count( (string) $primeira, $s ) > substr_count( (string) $primeira, $sep ) ) {
			$sep = $s;
		}
	}
	$fp = fopen( 'php://temp', 'r+' );
	fwrite( $fp, $conteudo );
	rewind( $fp );
	$cabecalho = fgetcsv( $fp, 0, $sep, '"', '' );
	$apelidos  = array(
		'email'    => array( 'email', 'e-mail', 'email address', 'endereco de email', 'endereco de e-mail' ),
		'nome'     => array( 'nome', 'name', 'nome completo', 'first name', 'contato' ),
		'empresa'  => array( 'empresa', 'company', 'nome da empresa' ),
		'telefone' => array( 'telefone', 'celular', 'whatsapp', 'phone', 'telefone celular' ),
		'tags'     => array( 'tags', 'tag' ),
	);
	$colunas = array();
	foreach ( (array) $cabecalho as $i => $h ) {
		$h = strtolower( remove_accents( trim( (string) $h ) ) );
		foreach ( $apelidos as $campo => $nomes ) {
			if ( ! isset( $colunas[ $campo ] ) && in_array( $h, $nomes, true ) ) {
				$colunas[ $campo ] = $i;
			}
		}
	}
	if ( ! isset( $colunas['email'] ) ) {
		return new WP_Error( 'csv', 'Não encontrei a coluna "email" na primeira linha do arquivo.' );
	}
	$linhas = array();
	while ( false !== ( $l = fgetcsv( $fp, 0, $sep, '"', '' ) ) ) {
		if ( array( null ) === $l ) {
			continue;
		}
		$linha = array();
		foreach ( $colunas as $campo => $i ) {
			$linha[ $campo ] = $l[ $i ] ?? '';
		}
		$linhas[] = $linha;
	}
	fclose( $fp );
	return $linhas;
}

/** $tipo: "aceite" (podem receber) ou "bloquear" (já se descadastraram em outra ferramenta). */
function wdm_importar( array $linhas, $tipo, $tags = array() ) {
	$n = array( 'novo' => 0, 'atualizado' => 0, 'bloqueado' => 0, 'invalido' => 0 );
	foreach ( $linhas as $l ) {
		$l['origem'] = 'Importação';
		$l['tags']   = array_merge( wdm_limpar_tags( $l['tags'] ?? '' ), wdm_limpar_tags( $tags ) );
		$opcoes      = 'aceite' === $tipo ? array( 'aceite' => true, 'prova' => 'Importação de planilha: aceite confirmado por quem importou.' ) : array();
		list( $id, $r ) = wdm_salvar_contato( $l, $opcoes );
		if ( 'bloquear' === $tipo && $id ) {
			wdm_bloquear_contato( $id, 'descadastrado', 'Importado como descadastrado' );
		}
		$n[ $r ]++;
	}
	return $n;
}

/* ---------- Ferramentas nativas do WordPress: exportar e apagar dados pessoais ---------- */

add_filter( 'wp_privacy_personal_data_exporters', function ( $e ) {
	$e['wd-mailing'] = array(
		'exporter_friendly_name' => 'WD Mailing',
		'callback'               => function ( $email ) {
			global $wpdb;
			$c     = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wdm_t( 'contatos' ) . ' WHERE email=%s', strtolower( trim( $email ) ) ) );
			$itens = array();
			if ( $c ) {
				$d = array();
				foreach ( array( 'nome', 'email', 'empresa', 'telefone', 'status', 'origem', 'criado_em' ) as $k ) {
					$d[] = array( 'name' => $k, 'value' => $c->$k );
				}
				$d[] = array( 'name' => 'tags', 'value' => implode( ', ', wdm_tags_do_contato( $c->id ) ) );
				foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . wdm_t( 'historico' ) . ' WHERE contato_id=%d', $c->id ) ) as $h ) {
					$d[] = array( 'name' => $h->tipo . ' (' . $h->criado_em . ' UTC)', 'value' => $h->detalhe );
				}
				foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT e.*, k.nome FROM ' . wdm_t( 'envios' ) . ' e JOIN ' . wdm_t( 'campanhas' ) . ' k ON k.id=e.campanha_id WHERE contato_id=%d', $c->id ) ) as $h ) {
					$d[] = array( 'name' => 'Campanha: ' . $h->nome, 'value' => sprintf( 'enviado: %s; aberto: %s; clicado: %s', $h->enviado_em, $h->aberto_em, $h->clicado_em ) );
				}
				$itens[] = array( 'group_id' => 'wd-mailing', 'group_label' => 'Mailing', 'item_id' => 'wdm-' . $c->id, 'data' => $d );
			}
			return array( 'data' => $itens, 'done' => true );
		},
	);
	return $e;
} );

add_filter( 'wp_privacy_personal_data_erasers', function ( $e ) {
	$e['wd-mailing'] = array(
		'eraser_friendly_name' => 'WD Mailing',
		'callback'             => function ( $email ) {
			global $wpdb;
			$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . wdm_t( 'contatos' ) . ' WHERE email=%s', strtolower( trim( $email ) ) ) );
			return array( 'items_removed' => $id && wdm_excluir_contato( $id ), 'items_retained' => false, 'messages' => array(), 'done' => true );
		},
	);
	return $e;
} );
