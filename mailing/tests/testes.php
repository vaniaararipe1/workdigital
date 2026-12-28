<?php
/**
 * Testes em um WordPress DESCARTÁVEL (apagam todas as tabelas do plugin):
 *   WDM_TESTES=1 wp eval-file mailing/tests/testes.php
 * Nenhuma chamada sai para a internet: a Brevo é simulada aqui.
 */
if ( '1' !== getenv( 'WDM_TESTES' ) || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	exit( "Recusado: rode só em WordPress local de teste, com WDM_TESTES=1.\n" );
}
global $wpdb;
$falhas = 0;
$ok     = function ( $nome, $cond, $extra = null ) use ( &$falhas ) {
	echo ( $cond ? 'ok    ' : 'FALHA ' ) . $nome . ( $cond ? '' : ' => ' . wp_json_encode( $extra, JSON_UNESCAPED_UNICODE ) ) . "\n";
	$falhas += $cond ? 0 : 1;
};
$zerar = function () use ( $wpdb ) {
	foreach ( array( 'contatos', 'tags', 'historico', 'bloqueios', 'campanhas', 'envios', 'links' ) as $t ) {
		$wpdb->query( 'TRUNCATE ' . wdm_t( $t ) );
	}
};
$porEmail = function ( $e ) use ( $wpdb ) {
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . wdm_t( 'contatos' ) . ' WHERE email=%s', $e ) );
};
$campanha = function ( $tags = array(), $corpo = null ) use ( $wpdb ) {
	$wpdb->insert( wdm_t( 'campanhas' ), array( 'nome' => 'Campanha Teste', 'assunto' => '{{primeiro_nome|Olá}}, novidade', 'previa' => 'prévia', 'corpo' => $corpo ?? '<p>Oi {{primeiro_nome|você}} da {{empresa|sua empresa}}</p><p>[botao url="https://exemplo.com/a?x=1&amp;y=2"]Ver & abrir[/botao]</p><p><a href="' . home_url( '/blog/' ) . '">blog</a></p>', 'publico' => wp_json_encode( $tags ), 'aviso' => '', 'criado_em' => wdm_agora() ) );
	return $wpdb->insert_id;
};

// Rota igual à do tema, com o formato usado pelo site.
$GLOBALS['tema_falha'] = false;
add_action( 'rest_api_init', function () {
	register_rest_route( 'wd/v1', '/contato', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => function () {
		return $GLOBALS['tema_falha'] ? new WP_Error( 'x', 'x', array( 'status' => 400 ) ) : array( 'ok' => true );
	} ) );
} );
$post = function ( $rota, $dados, $query = array() ) {
	$r = new WP_REST_Request( 'POST', $rota );
	$r->set_header( 'Content-Type', 'application/json' );
	$r->set_query_params( $query );
	$r->set_body( wp_json_encode( $dados ) );
	return rest_do_request( $r );
};

$chamadas = array();
$resposta = function () {
	static $i = 0;
	return array( 'response' => array( 'code' => 201 ), 'body' => wp_json_encode( array( 'messageId' => '<m' . ( ++$i ) . '@brevo>' ) ) );
};
add_filter( 'pre_http_request', function ( $x, $args, $url ) use ( &$chamadas, &$resposta ) {
	if ( false === strpos( $url, 'api.brevo.com' ) ) {
		return new WP_Error( 'bloqueado', 'sem rede nos testes' );
	}
	$chamadas[] = json_decode( $args['body'], true );
	return $resposta();
}, 10, 3 );
$modo = function ( $m, $limite = 280 ) {
	update_option( 'wdm_config', array( 'modo' => $m, 'brevo_chave' => 'falsa', 'limite_diario' => $limite ) );
};

echo "== Site\n";
$zerar();
delete_option( 'wdm_config' );
$post( '/wd/v1/contato', array( 'email' => 'antes@ex.com.br', 'marketing' => '1' ) );
$ok( 'desligado por padrão: formulário não entra', null === $porEmail( 'antes@ex.com.br' ) );
update_option( 'wdm_config', array( 'ligar_site' => 1 ) );
$post( '/wd/v1/contato', array( 'nome' => 'Ana Lima', 'email' => 'Ana@Ex.com.br', 'empresa' => 'Lima', 'marketing' => '1' ) );
$ok( 'com a caixinha marcada entra ativo', 'ativo' === $porEmail( 'ana@ex.com.br' )->status );
$post( '/wd/v1/contato', array( 'nome' => 'Bia', 'email' => 'bia@ex.com.br' ) );
$ok( 'sem a caixinha entra sem aceite', 'sem_consentimento' === $porEmail( 'bia@ex.com.br' )->status );
$post( '/wd/v1/contato', array( 'nome' => 'Outro', 'email' => 'ana@ex.com.br' ) );
$a = $porEmail( 'ana@ex.com.br' );
$ok( 'novo contato sem caixinha não retira o aceite nem troca o nome', 'ativo' === $a->status && 'Ana Lima' === $a->nome, $a );
$GLOBALS['tema_falha'] = true;
$post( '/wd/v1/contato', array( 'email' => 'erro@ex.com.br', 'marketing' => '1' ) );
$GLOBALS['tema_falha'] = false;
$ok( 'formulário recusado pelo tema não entra', null === $porEmail( 'erro@ex.com.br' ) );
$ok( 'dados estranhos não quebram o formulário', 200 === $post( '/wd/v1/contato', array( 'email' => array( 'x' ), 'nome' => array() ) )->get_status() );
$ok( 'newsletter entra ativa', 200 === $post( '/wd-mailing/v1/cadastro', array( 'email' => 'news@ex.com.br' ) )->get_status() && 'ativo' === $porEmail( 'news@ex.com.br' )->status );
$post( '/wd-mailing/v1/cadastro', array( 'email' => 'robo@ex.com.br', 'site_url' => 'http://x' ) );
$ok( 'robô na armadilha não entra', null === $porEmail( 'robo@ex.com.br' ) );
$ok( 'newsletter recusa email inválido', 400 === $post( '/wd-mailing/v1/cadastro', array( 'email' => 'nada' ) )->get_status() );

echo "== Consentimento e bloqueio\n";
wdm_bloquear_contato( $a->id, 'descadastrado' );
wdm_importar( array( array( 'email' => 'ana@ex.com.br' ) ), 'aceite' );
$ok( 'importação não reativa quem saiu', 'descadastrado' === $porEmail( 'ana@ex.com.br' )->status );
wdm_excluir_contato( $a->id );
$n = wdm_importar( array( array( 'email' => 'ana@ex.com.br' ) ), 'aceite' );
$ok( 'nem depois de excluído', 1 === $n['bloqueado'] && null === $porEmail( 'ana@ex.com.br' ), $n );
$post( '/wd/v1/contato', array( 'nome' => 'Ana', 'email' => 'ana@ex.com.br', 'marketing' => '1' ) );
$ok( 'a própria pessoa pode voltar pelo site', 'ativo' === $porEmail( 'ana@ex.com.br' )->status );
wdm_bloquear_contato( $porEmail( 'ana@ex.com.br' )->id, 'reclamou' );
$post( '/wd/v1/contato', array( 'email' => 'ana@ex.com.br', 'marketing' => '1' ) );
$ok( 'quem marcou spam não volta', 'reclamou' === $porEmail( 'ana@ex.com.br' )->status );

echo "== CSV\n";
$l = wdm_ler_csv( "\xEF\xBB\xBFNome;E-mail;Empresa;Tags\r\n\"Silva; João\";joao@ex.com.br;ACME;\"cliente, sp\"\r\nX;invalido;;\r\n" );
$ok( 'ponto e vírgula, BOM e aspas', 'Silva; João' === $l[0]['nome'] && 2 === count( $l ), $l );
$n = wdm_importar( $l, 'aceite', 'rd' );
$ok( 'importa 1 e rejeita 1', 1 === $n['novo'] && 1 === $n['invalido'], $n );
$ok( 'tags da planilha e gerais', array( 'cliente', 'rd', 'sp' ) === wdm_tags_do_contato( $porEmail( 'joao@ex.com.br' )->id ) );
$l = wdm_ler_csv( mb_convert_encoding( "email,nome\nze@ex.com.br,José", 'Windows-1252', 'UTF-8' ) );
$ok( 'acentos do Excel antigo', 'José' === $l[0]['nome'], $l );
$ok( 'sem coluna email dá erro claro', is_wp_error( wdm_ler_csv( "a,b\n1,2" ) ) );
wdm_importar( array( array( 'email' => 'saiu@ex.com.br' ) ), 'bloquear' );
$n = wdm_importar( array( array( 'email' => 'saiu@ex.com.br' ) ), 'aceite' );
$ok( 'lista de descadastrados bloqueia', 'descadastrado' === $porEmail( 'saiu@ex.com.br' )->status && 1 === $n['bloqueado'], $n );
$ok( 'exportação neutraliza fórmulas', "'=A1" === wdm_celula_segura( '=A1' ) && '+55 13 9999-0000' === wdm_celula_segura( '+55 13 9999-0000' ) );

echo "== Mensagem\n";
$k   = wdm_campanha( $campanha() );
$p   = (object) array( 'id' => 1, 'nome' => '<b>Eva</b> Reis', 'empresa' => '', 'email' => 'e@ex.com.br' );
$msg = wdm_montar( $k, $p, 77 );
$ok( 'nome malicioso é escapado', false === strpos( $msg['html'], '<b>Eva' ) );
$ok( 'texto alternativo quando vazio', false !== strpos( $msg['html'], 'sua empresa' ) );
$ok( 'botão convertido', false === strpos( $msg['html'], '[botao' ) && false !== strpos( $msg['html'], 'Ver &amp; abrir' ), $msg['html'] );
$urls = $wpdb->get_col( 'SELECT url FROM ' . wdm_t( 'links' ) );
$ok( 'link externo intacto', in_array( 'https://exemplo.com/a?x=1&y=2', $urls, true ), $urls );
$ok( 'link do site com UTM', (bool) preg_grep( '/blog\/\?utm_source=mailing.*campanha-teste/', $urls ), $urls );
$ok( 'descadastro em HTML e texto', false !== strpos( $msg['html'], 'wdm=sair' ) && false !== strpos( $msg['texto'], 'wdm=sair' ) );
$ok( 'prévia não rastreia', false === strpos( wdm_montar( $k, $p )['html'], 'wdm=' ) );
foreach ( wdm_modelos() as $m ) {
	$h = wdm_montar( (object) ( $m + array( 'id' => 0, 'previa' => '' ) ), (object) array( 'id' => 1, 'nome' => '', 'empresa' => '', 'email' => 'a@b.c' ) );
	$ok( 'modelo ' . $m['nome'], ! preg_match( '/\{\{|\[botao/', $h['html'] . $h['assunto'] ) );
}

echo "== Envio\n";
$semear = function ( $qtd ) use ( $zerar ) {
	$zerar();
	for ( $i = 1; $i <= $qtd; $i++ ) {
		wdm_salvar_contato( array( 'email' => "p$i@ex.com.br", 'nome' => "Pessoa $i", 'tags' => $i % 2 ? 'impar' : 'par' ), array( 'aceite' => true ) );
	}
	wdm_salvar_contato( array( 'email' => 'semaceite@ex.com.br' ) );
};
$sts = function ( $id ) use ( $wpdb ) {
	return $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) n FROM ' . wdm_t( 'envios' ) . ' WHERE campanha_id=%d GROUP BY status', $id ), OBJECT_K );
};
$semear( 6 );
$modo( 'simulado' );
$id = $campanha();
wdm_agendar( $id, wdm_agora() );
wdm_processar();
$ok( 'simulação conclui sem chamar a Brevo', 'concluida' === wdm_campanha( $id )->status && 6 === (int) wdm_resultados( $id )->enviados && ! $chamadas );

$modo( 'brevo' );
$id = $campanha( array( 'par' ) );
wdm_agendar( $id, gmdate( 'Y-m-d H:i:s', time() + 3600 ) );
wdm_processar();
$ok( 'agendada não sai antes da hora', ! $chamadas && 'agendada' === wdm_campanha( $id )->status );
wdm_agendar( $id, wdm_agora() );
wdm_processar();
wdm_processar();
$paras = array_map( function ( $c ) { return $c['to'][0]['email']; }, $chamadas );
sort( $paras );
$ok( 'só a tag escolhida, uma vez cada', array( 'p2@ex.com.br', 'p4@ex.com.br', 'p6@ex.com.br' ) === $paras, $paras );
$ok( 'não dá para reenviar campanha concluída', true !== wdm_agendar( $id, wdm_agora() ) );
$ok( 'personaliza o assunto', 'Pessoa, novidade' === $chamadas[0]['subject'], $chamadas[0]['subject'] );

$tok = get_option( 'wdm_token_webhook' );
$ok( 'webhook sem token é recusado', in_array( $post( '/wd-mailing/v1/brevo', array( 'event' => 'spam' ) )->get_status(), array( 401, 403 ), true ) );
$ev = function ( $tipo, $c ) use ( $post, $tok ) {
	return $post( '/wd-mailing/v1/brevo', array( 'event' => $tipo, 'X-Mailin-custom' => $c['headers']['X-Mailin-custom'], 'reason' => 'motivo' ), array( 'token' => $tok ) )->get_status();
};
$ev( 'delivered', $chamadas[0] );
$ev( 'hard_bounce', $chamadas[1] );
$ev( 'spam', $chamadas[2] );
$post( '/wd-mailing/v1/brevo', array( 'event' => 'delivered', 'message-id' => '<m3@brevo>' ), array( 'token' => $tok ) );
$r = wdm_resultados( $id );
$ok( 'entregas e erros no relatório', 2 === (int) $r->entregues && 1 === (int) $r->erros, $r );
$ok( 'email inexistente e spam são bloqueados', 'invalido' === $porEmail( $chamadas[1]['to'][0]['email'] )->status && 'reclamou' === $porEmail( $chamadas[2]['to'][0]['email'] )->status );

$semear( 5 );
$chamadas = array();
$modo( 'brevo', 2 );
$id = $campanha();
wdm_agendar( $id, wdm_agora() );
wdm_processar();
wdm_processar();
$ok( 'respeita o limite diário', 2 === count( $chamadas ) && 'enviando' === wdm_campanha( $id )->status, count( $chamadas ) );
wdm_bloquear_contato( $porEmail( 'p5@ex.com.br' )->id, 'descadastrado' );
$wpdb->query( 'UPDATE ' . wdm_t( 'envios' ) . " SET enviado_em='2020-01-01 00:00:00' WHERE enviado_em IS NOT NULL" );
wdm_processar();
$ok( 'continua no dia seguinte', 4 === count( $chamadas ), count( $chamadas ) );
$wpdb->query( 'UPDATE ' . wdm_t( 'envios' ) . " SET enviado_em='2020-01-01 00:00:00' WHERE enviado_em IS NOT NULL" );
wdm_processar();
$ok( 'quem saiu no meio não recebe', 4 === count( $chamadas ) && 'concluida' === wdm_campanha( $id )->status && isset( $sts( $id )['cancelado'] ), $sts( $id ) );

$boa = $resposta;
foreach ( array(
	array( 'chave recusada pausa sem perder a fila', array( 'response' => array( 'code' => 401 ), 'body' => '{"code":"unauthorized","message":"Key not found"}' ), 'pausada', 5, 1 ),
	array( 'três erros seguidos pausam', array( 'response' => array( 'code' => 400 ), 'body' => '{"code":"invalid_parameter","message":"sender"}' ), 'pausada', 2, 3 ),
	array( 'serviço fora do ar mantém na fila', array( 'response' => array( 'code' => 503 ), 'body' => '' ), 'pausada', 5, 3 ),
	array( 'tempo esgotado não repete', new WP_Error( 'h', 'cURL error 28: Operation timed out' ), 'pausada', 2, 3 ),
) as $caso ) {
	$semear( 5 );
	$modo( 'brevo' );
	$chamadas = array();
	$resposta = function () use ( $caso ) { return $caso[1]; };
	$id       = $campanha();
	wdm_agendar( $id, wdm_agora() );
	wdm_processar();
	$ok( $caso[0], wdm_campanha( $id )->status === $caso[2] && (int) ( $sts( $id )['pendente']->n ?? 0 ) === $caso[3] && count( $chamadas ) === $caso[4], array( wdm_campanha( $id )->status, $sts( $id ), count( $chamadas ) ) );
}
$resposta = $boa;

echo "== Privacidade\n";
$ex = apply_filters( 'wp_privacy_personal_data_exporters', array() )['wd-mailing']['callback']( 'p1@ex.com.br' );
$ok( 'exporta os dados da pessoa', 1 === count( $ex['data'] ) );
apply_filters( 'wp_privacy_personal_data_erasers', array() )['wd-mailing']['callback']( 'p1@ex.com.br' );
$ok( 'apaga os dados da pessoa', null === $porEmail( 'p1@ex.com.br' ) );
$ok( 'sem erros de banco', '' === $wpdb->last_error, $wpdb->last_error );

$zerar();
delete_option( 'wdm_config' );
echo $falhas ? "\n$falhas FALHA(S)\n" : "\nTudo certo.\n";
exit( $falhas ? 1 : 0 );
