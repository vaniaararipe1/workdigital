# WD Mailing

Plugin de email marketing para o WordPress da Work Digital (workdigital.art.br). O painel fica em **wp-admin → Mailing**.

## Instalar

1. Gere o arquivo: `cd mailing && zip -r wd-mailing.zip wd-mailing`
2. No WordPress: Plugins → Adicionar plugin → Enviar plugin → `wd-mailing.zip` → Ativar.

O plugin nasce em **modo simulação**: nenhum email sai até você escolher "Envio real" em Configurações.

## Ligar o formulário do site

A ligação nasce **desligada**. Para ativar: Configurações → Formulário do site.

## Ligar o envio real (Brevo)

1. Crie a conta e autentique o domínio na Brevo, com os registros de DNS que ela indicar.
2. Mantenha **um só** registro SPF (`v=spf1`) no domínio. Dois registros invalidam a verificação.
3. Coloque a chave no `wp-config.php`: `define( 'WDM_BREVO_CHAVE', '...' );` (ou em Configurações).
4. Cadastre na Brevo, como webhook transacional, o endereço mostrado em Configurações. Eventos: delivered, hard bounce, soft bounce, blocked, invalid, spam e unsubscribed.
5. Escolha "Envio real", ajuste o limite de 24 horas ao plano e envie um teste para você.

Confira no primeiro teste se o cabeçalho `List-Unsubscribe` chegou: a documentação da Brevo não garante que ele seja aceito pela API. O link de descadastro no rodapé funciona de qualquer forma.

## Quem entra na lista

| Origem | Situação |
|---|---|
| Formulário de contato, caixinha marcada | Ativo |
| Formulário de contato, sem a caixinha | Sem aceite: fica guardado, não recebe campanhas |
| `[wd_newsletter]` | Ativo |
| Planilha | Ativo, com aceite confirmado por quem importa |

Quem se descadastrou só volta por conta própria, pelo site. Quem marcou spam não volta. Popups da RD Station não passam pelo WordPress e não entram aqui.

Com a ligação ativa, o plugin depende do endpoint `/wd/v1/contato` do tema e dos campos `nome`, `email`, `empresa` e `marketing`.

## Envio

A fila roda a cada minuto pelo WP-Cron, com até 25 emails por vez. O WP-Cron depende de visitas ao site; para horários exatos, configure um cron real na hospedagem para `wp-cron.php?doing_wp_cron`.

Três erros seguidos, chave recusada ou falta de créditos pausam a campanha. Se a Brevo não responde a tempo, o email fica como erro e não é reenviado, para ninguém receber em dobro.

## Testes

Em um WordPress local descartável (apaga as tabelas do plugin):

```bash
WDM_TESTES=1 wp eval-file mailing/tests/testes.php
```
