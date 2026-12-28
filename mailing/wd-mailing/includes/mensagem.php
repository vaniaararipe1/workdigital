<?php
/** Montagem do email: modelo com a marca, personalização e links rastreados. */
defined( 'ABSPATH' ) || exit;

function wdm_modelos() {
	return array(
		'novidades' => array(
			'nome'    => 'Novidades',
			'assunto' => '{{primeiro_nome|Olá}}, novidades da Work Digital',
			'corpo'   => "<h2>Título da novidade</h2>\n<p>Olá, {{primeiro_nome|tudo bem?}}</p>\n<p>Conte aqui, em duas ou três frases, o que há de novo e por que isso interessa a quem lê.</p>\n<p>[botao url=\"https://workdigital.art.br/\"]Ver no site[/botao]</p>",
		),
		'blog'      => array(
			'nome'    => 'Artigo do blog',
			'assunto' => 'Novo no blog: título do artigo',
			'corpo'   => "<h2>Título do artigo</h2>\n<p>Olá, {{primeiro_nome|tudo bem?}}</p>\n<p>Resuma o problema que o artigo resolve. Dê um motivo para a pessoa clicar.</p>\n<p>[botao url=\"https://workdigital.art.br/blog/\"]Ler o artigo[/botao]</p>",
		),
		'conversa'  => array(
			'nome'    => 'Convite para conversa',
			'assunto' => '{{primeiro_nome|Olá}}, vamos falar sobre o seu site?',
			'corpo'   => "<p>Olá, {{primeiro_nome|tudo bem?}}</p>\n<p>Explique em uma frase o que você pode resolver para a pessoa.</p>\n<ul>\n<li>Primeiro benefício</li>\n<li>Segundo benefício</li>\n</ul>\n<p>[botao url=\"https://workdigital.art.br/contato/\"]Quero conversar[/botao]</p>\n<p>Se preferir, é só responder a este email.</p>",
		),
	);
}

/** Campos: {{nome}}, {{primeiro_nome}}, {{empresa}}, {{email}}. Alternativa se vazio: {{primeiro_nome|tudo bem?}}. */
function wdm_personalizar( $texto, $contato, $html ) {
	$valores = array(
		'nome'          => $contato->nome,
		'primeiro_nome' => strtok( trim( $contato->nome ) . ' ', ' ' ) ?: '',
		'empresa'       => $contato->empresa,
		'email'         => $contato->email,
	);
	return preg_replace_callback( '/\{\{\s*(nome|primeiro_nome|empresa|email)\s*(?:\|([^{}]*))?\}\}/u', function ( $m ) use ( $valores, $html ) {
		if ( '' !== $valores[ $m[1] ] ) {
			return $html ? esc_html( $valores[ $m[1] ] ) : $valores[ $m[1] ];
		}
		return isset( $m[2] ) ? trim( $m[2] ) : ''; // No HTML, já passou pelo kses junto com o corpo.
	}, $texto );
}

function wdm_url_publica( array $args ) {
	return add_query_arg( $args, home_url( '/' ) );
}

function wdm_url_descadastro( $contato_id, $envio_id ) {
	return wdm_url_publica( array( 'wdm' => 'sair', 'c' => $contato_id, 'e' => $envio_id, 'h' => wdm_assinar( "sair:$contato_id:$envio_id" ) ) );
}

function wdm_id_do_link( $campanha_id, $url ) {
	global $wpdb;
	static $cache = array();
	$hash = md5( $url );
	if ( ! isset( $cache[ $campanha_id ][ $hash ] ) ) {
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . wdm_t( 'links' ) . ' (campanha_id,hash,url) VALUES (%d,%s,%s)', $campanha_id, $hash, $url ) );
		$cache[ $campanha_id ][ $hash ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . wdm_t( 'links' ) . ' WHERE campanha_id=%d AND hash=%s', $campanha_id, $hash ) );
	}
	return $cache[ $campanha_id ][ $hash ];
}

/** Marca links do próprio site com UTM, para a campanha aparecer no Google Analytics. */
function wdm_com_utm( $url, $campanha ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$meu  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	if ( preg_replace( '/^www\./', '', $host ) !== preg_replace( '/^www\./', '', $meu ) || false !== strpos( $url, 'utm_' ) ) {
		return $url;
	}
	return add_query_arg( array( 'utm_source' => 'mailing', 'utm_medium' => 'email', 'utm_campaign' => sanitize_title( $campanha->nome ) ), $url );
}

/** Com $envio_id = 0 (prévia e teste) não há rastreamento. */
function wdm_montar( $campanha, $contato, $envio_id = 0 ) {
	$corpo = wpautop( wp_kses_post( $campanha->corpo ) );
	$corpo = preg_replace_callback(
		'/\[botao\s+url=(?:"|&quot;|&#8221;|&#8220;|“|”)(.+?)(?:"|&quot;|&#8221;|&#8220;|“|”)\s*\](.*?)\[\/botao\]/su',
		function ( $m ) {
			return '<a class="wdm-botao" href="' . esc_url( html_entity_decode( wp_strip_all_tags( $m[1] ) ) ) . '">' . esc_html( html_entity_decode( wp_strip_all_tags( $m[2] ), ENT_QUOTES, 'UTF-8' ) ) . '</a>';
		},
		$corpo
	);

	// Leitores de email ignoram folhas de estilo: o visual vai em cada tag.
	$estilos = array(
		'P'   => 'margin:0 0 16px;',
		'H1'  => 'margin:0 0 16px;font-size:26px;line-height:1.25;color:#262626;',
		'H2'  => 'margin:0 0 16px;font-size:22px;line-height:1.3;color:#262626;',
		'H3'  => 'margin:0 0 12px;font-size:18px;line-height:1.35;color:#262626;',
		'UL'  => 'margin:0 0 16px;padding-left:22px;',
		'OL'  => 'margin:0 0 16px;padding-left:22px;',
		'LI'  => 'margin:0 0 6px;',
		'IMG' => 'max-width:100%;height:auto;border:0;',
		'A'   => 'color:#6025e1;',
	);
	$tags = new WP_HTML_Tag_Processor( $corpo );
	while ( $tags->next_tag() ) {
		$tag = $tags->get_tag();
		if ( ! isset( $estilos[ $tag ] ) ) {
			continue;
		}
		$estilo = $estilos[ $tag ];
		if ( 'A' === $tag ) {
			if ( $tags->has_class( 'wdm-botao' ) ) {
				$estilo = 'display:inline-block;background:#6025e1;color:#ffffff;text-decoration:none;font-weight:bold;padding:14px 26px;border-radius:8px;';
			}
			$href = (string) $tags->get_attribute( 'href' );
			if ( preg_match( '#^https?://#i', $href ) ) {
				$href = wdm_com_utm( $href, $campanha );
				if ( $envio_id ) {
					$link = wdm_id_do_link( $campanha->id, $href );
					$href = wdm_url_publica( array( 'wdm' => 'clique', 'e' => $envio_id, 'l' => $link, 'h' => wdm_assinar( "clique:$envio_id:$link" ) ) );
				}
				$tags->set_attribute( 'href', $href );
			}
		}
		$tags->set_attribute( 'style', $estilo . (string) $tags->get_attribute( 'style' ) );
	}
	$corpo = $tags->get_updated_html();

	$sair  = $envio_id ? wdm_url_descadastro( $contato->id, $envio_id ) : '#';
	$pixel = $envio_id ? '<img src="' . esc_url( wdm_url_publica( array( 'wdm' => 'abriu', 'e' => $envio_id, 'h' => wdm_assinar( "abriu:$envio_id" ) ) ) ) . '" width="1" height="1" alt="" style="display:block;border:0;">' : '';
	$previa = $campanha->previa ? '<div style="display:none;max-height:0;overflow:hidden;">' . esc_html( $campanha->previa ) . '</div>' : '';
	$corpo  = wdm_personalizar( $corpo, $contato, true );
	$previa = wdm_personalizar( $previa, $contato, true );

	$html = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( wdm_personalizar( $campanha->assunto, $contato, false ) ) . '</title></head>'
		. '<body style="margin:0;padding:0;background:#f3f1f8;">' . $previa
		. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f1f8;"><tr><td align="center" style="padding:24px 12px;">'
		. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:12px;">'
		. '<tr><td style="padding:28px 32px 8px;"><a href="' . esc_url( home_url( '/' ) ) . '"><img src="' . esc_url( plugins_url( 'assets/logo.png', WDM_ARQUIVO ) ) . '" width="150" alt="Work Digital" style="display:block;border:0;width:150px;height:auto;"></a></td></tr>'
		. '<tr><td style="padding:16px 32px 24px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.6;color:#3a3846;">' . $corpo . '</td></tr>'
		. '</table>'
		. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;"><tr><td align="center" style="padding:20px 32px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#5e5d6e;">'
		. 'Você recebe este email porque aceitou receber conteúdos da Work Digital.<br><a href="' . esc_url( $sair ) . '" style="color:#5e5d6e;text-decoration:underline;">Não quero mais receber</a><br>' . esc_html( wdm_config( 'rodape' ) ) . $pixel
		. '</td></tr></table></td></tr></table></body></html>';

	$texto = preg_replace_callback( '#<a\b[^>]*href="([^"]*)"[^>]*>(.*?)</a>#s', function ( $m ) {
		return $m[2] . ' (' . $m[1] . ')';
	}, $corpo );
	$texto = preg_replace( '#</(p|h\d|li|ul|ol)>|<br\s*/?>#i', "$0\n", $texto );
	$texto = trim( preg_replace( "/\n{3,}/", "\n\n", html_entity_decode( wp_strip_all_tags( $texto ), ENT_QUOTES, 'UTF-8' ) ) );
	$texto .= "\n\n--\nNão quero mais receber: $sair\n" . wdm_config( 'rodape' );

	return array(
		'assunto' => trim( preg_replace( '/\s+/u', ' ', wdm_personalizar( $campanha->assunto, $contato, false ) ) ),
		'html'    => $html,
		'texto'   => $texto,
		'sair'    => $envio_id ? $sair : '',
	);
}
