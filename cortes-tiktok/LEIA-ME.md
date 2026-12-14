# ✂️ Cortes TikTok

Feito para cortes de **podcasts, mesacasts, videocasts e lives**.

1. **🔥 Sugere vídeos em alta**: a aba "Sugestões em alta" lista episódios longos com mais visualizações por hora (o que está repercutindo agora). Você filtra por hoje, semana ou mês e por nicho, e com um clique manda gerar os cortes.
2. **Aceita vídeo de qualquer duração**: 10 minutos, 1 hora, 7 horas ou mais. Não há limite, porque o vídeo é lido em partes.
3. **Lê o vídeo inteiro**: usa a legenda do YouTube ou transcreve o áudio com o Whisper.
4. **Corta por assunto completo, não por tempo fixo**: o sistema mapeia os assuntos da conversa e cada corte começa onde o tema/pergunta começa e termina quando o assunto se encerra (resposta completa, desfecho da história, punchline). A duração de cada corte é definida pelo próprio assunto, normalmente entre 40 s e 3 min, podendo chegar a 10 min (o limite do TikTok).
5. **Todo corte sai legendado**: legenda animada com a palavra falada em amarelo. Se faltar transcrição em algum trecho, o sistema transcreve aquele trecho na hora.
6. **Gera o vídeo vertical 9:16 (1080×1920)**: o enquadramento segue o rosto de quem está em cena e muda junto a cada troca de câmera do podcast. Em planos abertos com várias pessoas, usa o vídeo inteiro com fundo desfocado.
7. **Mostra um título-gancho** nos 3 primeiros segundos.
8. **Gera a thumb (capa)** de cada corte com texto grande e uma palavra em destaque.
9. **Escreve a legenda do post e as hashtags de cada corte**: nome do podcast/convidado, tema do corte, nicho e tags amplas. O botão "Copiar legenda + hashtags" já copia tudo pronto para colar no TikTok.
10. Deixa tudo para **baixar em MP4** (H.264 + AAC, 30 fps, volume ajustado), um corte por vez ou todos num ZIP com um `.txt` de legendas e hashtags.

Tudo roda **no seu computador**. Nada é enviado para servidores, a não ser o texto da transcrição, que vai para o Claude quando o modo IA está ligado.

---

## Instalação (uma vez só)

### Windows
Abra o **PowerShell** e rode:
```
winget install Python.Python.3.12
winget install Gyan.FFmpeg
winget install DenoLand.Deno
```
Feche e abra o PowerShell de novo. Depois é só dar **dois cliques em `iniciar.bat`**.

### Mac
```
brew install python ffmpeg deno
./iniciar.sh
```

### Linux
```
sudo apt install python3 python3-venv ffmpeg
curl -fsSL https://deno.land/install.sh | sh
./iniciar.sh
```

Na primeira execução ele instala as dependências, o que leva alguns minutos. Depois o navegador abre sozinho em **http://localhost:8000**.

---

## 📱 Usar no celular (e postar direto no TikTok/Instagram)

O computador faz o trabalho pesado: baixa, transcreve e corta. Isso é necessário porque o YouTube bloqueia servidores na nuvem. O celular acessa por um **link seguro (https) com senha**, de qualquer lugar, inclusive no 4G.

1. No computador, abra pelo arquivo **`iniciar-celular.bat`** (Windows) ou **`./iniciar-celular.sh`** (Mac/Linux).
   - Na primeira vez ele instala o `cloudflared`, o programa gratuito da Cloudflare que cria o link seguro.
   - No Mac: `brew install cloudflared`.
2. Aparecem o **link**, a **senha** e um **QR code**, na janela preta e também no botão **📱 Usar no celular** da página.
3. No celular, aponte a câmera para o QR code (ou digite o link) e entre com a senha.
   - O celular fica conectado: não precisa digitar a senha de novo.
4. Para usar como app, toque no menu do navegador e depois em **Adicionar à tela inicial**.
5. Em cada corte, toque em **📲 Postar no TikTok / Instagram**:
   - 1º toque: copia a legenda + hashtags e prepara o vídeo (mostra a porcentagem);
   - 2º toque: abre o menu de compartilhar do celular. Escolha **TikTok**, **Instagram** ou **Salvar vídeo**;
   - no app, cole a legenda na descrição: ela já está copiada.

Importante:
- O computador e a janela do programa precisam ficar **ligados** enquanto você usa no celular.
- O link muda cada vez que você abre o `iniciar-celular`. É só ler o QR code de novo.
- A senha fica guardada em `saida/.senha`. Para definir a sua, use a variável `CORTES_SENHA`. Depois de 10 senhas erradas, o acesso fica bloqueado por 10 minutos.
- Pelo celular, prefira colar **links do YouTube**. Enviar arquivo de vídeo do celular funciona só para arquivos de até ~100 MB (limite do link gratuito).

## Ligar a IA (recomendado)

A IA escolhe trechos com muito mais critério: história completa, gancho forte, final com impacto. Ela também escreve os títulos, os textos das thumbs e as legendas dos posts. Sem a IA, o sistema ainda funciona, mas os títulos saem tirados direto da fala.

1. Crie uma conta em https://platform.claude.com e gere uma **API key**.
2. Antes de iniciar, defina a chave:
   - **Windows (PowerShell):** `setx ANTHROPIC_API_KEY "sua-chave"` (depois feche e abra o terminal)
   - **Mac/Linux:** `export ANTHROPIC_API_KEY="sua-chave"`. Para ficar permanente, coloque essa linha no `~/.zshrc` ou `~/.bashrc`.

Quando a IA está ativa, o selo no topo da página mostra **"IA ativa (Claude)"**.
O modelo usado é o `claude-opus-5-5`. Para trocar, defina a variável `CLAUDE_MODEL`.
Se o Claude recusar algum trecho, o sistema tenta de novo automaticamente com outro modelo. Isso é o "fallback" do servidor. Se mesmo assim falhar, ele usa o modo automático.

Com a IA ligada, a aba de sugestões também ganha uma nota de **potencial de cortes** e ideias de cortes prováveis para cada vídeo.

**Custo aproximado:** uma live de 1 hora gera em torno de 15 a 20 mil tokens de transcrição, o que dá alguns centavos de dólar por vídeo.

---

## Sugestões em alta

Na aba **🔥 Sugestões em alta**:
- escolha o período: **Hoje**, **Esta semana** ou **Este mês**;
- se quiser, digite um nicho ou um nome (ex.: `futebol`, `humor`, `política`, `podpah, flow podcast`);
- clique em **Buscar**. O ranking usa **visualizações por hora desde a publicação**, que mostra o que está crescendo agora, e não só o total de views. Só entram vídeos com mais de 20 min, em português, que não sejam de canais de cortes.

A busca usa a mesma região da sua internet (no Brasil, resultados do Brasil). Para resultados mais precisos, com data exata, comentários e região fixada no Brasil, crie uma chave gratuita da **YouTube Data API v3** no Google Cloud Console e defina `YOUTUBE_API_KEY`, do mesmo jeito que a chave do Claude.

Os termos buscados por padrão ficam em `pipeline/trending.py` (`DEFAULT_QUERIES`). Você também pode trocá-los pela variável `TRENDING_QUERIES="termo1;termo2;termo3"`.

## Como usar

1. Cole o link do YouTube e clique em **Gerar cortes**. Você também pode usar a aba **Enviar arquivo** com um MP4 do seu computador.
2. Acompanhe a barra de progresso. Os cortes aparecem na tela conforme ficam prontos, do melhor para o pior. A nota amarela é o potencial viral estimado.
3. Em cada corte você pode:
   - assistir e alternar entre **Vídeo** e **Thumb**;
   - clicar em **⬇ MP4** para baixar o vídeo;
   - clicar em **⬇ Thumb** para baixar a capa;
   - usar **Copiar legenda** para levar o texto e as hashtags para o post;
   - abrir **ver no original** para conferir o trecho na live.
4. **Baixar todos (ZIP)** traz todos os vídeos, todas as thumbs e um arquivo `.txt` com títulos e legendas.

Os arquivos ficam salvos na pasta `saida/`, uma subpasta por vídeo.

### Opções
| Opção | O que faz |
|---|---|
| Quantidade de cortes | "Automático" gera todos os assuntos com nota boa (60+), no mínimo 3. Uma live de 6 h pode render dezenas de cortes. Você também pode fixar um número |
| Enquadramento | **Seguir o rosto**: corta na pessoa em cena e acompanha as trocas de câmera (ideal para podcast e mesacast). **Fundo desfocado**: mostra a cena inteira (bom para planos abertos, jogos e telas). **Automático**: escolhe sozinho |
| Transcrição | A legenda do YouTube é instantânea. O Whisper é mais preciso, mas demora mais (veja abaixo) |
| Download | **Só os trechos**: baixa apenas o áudio e depois só os pedaços escolhidos. É o ideal para lives de 5 a 7 h, porque economiza GBs |

### Tempo de processamento (estimativa)
- Vídeo de 30 min com legenda do YouTube: **2 a 5 min**
- Live de 6 h com legenda do YouTube: **10 a 20 min**
- Com Whisper "small" no processador: cerca de **1/4 a 1/3 do tempo do vídeo**. Com placa de vídeo NVIDIA fica de 5 a 10 vezes mais rápido.

---

## Problemas comuns

**"O YouTube pediu login/confirmação (não sou um robô)"**
Use os cookies do seu navegador, onde você já está logado no YouTube. Feche o navegador e rode:
- Windows: `setx YTDLP_COOKIES_FROM_BROWSER chrome` (ou `firefox`, `edge`, `brave`)
- Mac/Linux: `export YTDLP_COOKIES_FROM_BROWSER=chrome`

Outra saída é baixar o vídeo por outro meio e usar a aba **Enviar arquivo**.

**"A live ainda está acontecendo"**
Espere a live terminar e o YouTube terminar de processar o vídeo. Isso pode levar algumas horas em lives longas.

**O download parou de funcionar de repente**
O YouTube muda com frequência. O `iniciar` já atualiza o `yt-dlp` toda vez que abre, então basta fechar e abrir de novo.

---

## Direitos autorais
Use em vídeos **seus** ou em vídeos cujo dono autorizou os cortes (muitos canais têm programa oficial de cortes). Publicar cortes de terceiros sem permissão pode gerar strike e derrubar a sua conta.

## Estrutura
```
app.py                 servidor web (FastAPI)
static/index.html      interface
pipeline/media.py      download (yt-dlp), legendas, Whisper, volume do áudio
pipeline/highlights.py cortes por assunto completo (Claude ou segmentação automática)
pipeline/trending.py   sugestões de vídeos em alta
pipeline/render.py     vídeo vertical, legendas animadas (ASS) e thumbs
pipeline/jobs.py       fila de processamento
pipeline/remote.py     modo celular: link seguro (Cloudflare Tunnel) + senha
fonts/                 Anton e Montserrat (licença OFL)
```
