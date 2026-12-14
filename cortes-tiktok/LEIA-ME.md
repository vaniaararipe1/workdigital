# ✂️ Cortes TikTok

Você cola o link de um vídeo ou de uma live do YouTube (de 15 minutos a 7 horas ou mais) e o sistema:

1. **lê o vídeo**: pega a legenda do YouTube ou transcreve o áudio com o Whisper;
2. **escolhe os melhores trechos**: com IA (Claude) ou com uma análise automática que não usa IA;
3. **corta em formato vertical 9:16 (1080×1920)**: segue o rosto de quem fala ou usa o vídeo inteiro com fundo desfocado;
4. **coloca legendas animadas**: a palavra que está sendo falada fica em amarelo, como nos cortes virais;
5. **mostra um título-gancho** nos 3 primeiros segundos;
6. **gera a thumb (capa)** de cada corte: escolhe o quadro mais nítido, de preferência com o rosto, e coloca um texto grande com uma palavra em destaque;
7. **escreve a legenda do post** com hashtags (no modo IA);
8. deixa tudo para **baixar em MP4** (H.264 + AAC, 30 fps, áudio com volume ajustado, pronto para o TikTok), um corte por vez ou todos num ZIP.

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

## Ligar a IA (recomendado)

A IA escolhe trechos com muito mais critério: história completa, gancho forte, final com impacto. Ela também escreve os títulos, os textos das thumbs e as legendas dos posts. Sem a IA, o sistema ainda funciona, mas os títulos saem tirados direto da fala.

1. Crie uma conta em https://platform.claude.com e gere uma **API key**.
2. Antes de iniciar, defina a chave:
   - **Windows (PowerShell):** `setx ANTHROPIC_API_KEY "sua-chave"` (depois feche e abra o terminal)
   - **Mac/Linux:** `export ANTHROPIC_API_KEY="sua-chave"`. Para ficar permanente, coloque essa linha no `~/.zshrc` ou `~/.bashrc`.

Quando a IA está ativa, o selo no topo da página mostra **"IA ativa (Claude)"**.
O modelo usado é o `claude-opus-5-5`. Para trocar, defina a variável `CLAUDE_MODEL`.
Se o Claude recusar algum trecho, o sistema tenta de novo automaticamente com outro modelo. Isso é o "fallback" do servidor. Se mesmo assim falhar, ele usa o modo automático.

**Custo aproximado:** uma live de 1 hora gera em torno de 15 a 20 mil tokens de transcrição, o que dá alguns centavos de dólar por vídeo.

---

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
| Quantidade de cortes | "Automático" ajusta pela duração: 3 cortes para até 10 min, 8 para 1 h, 12 para 3 h e até 25 para lives longas |
| Duração mín./máx. | Tamanho de cada corte. O padrão é de 25 a 75 s, que funciona bem no TikTok |
| Enquadramento | **Seguir o rosto**: corta na pessoa (bom para podcast e câmera única). **Fundo desfocado**: mostra a cena inteira (bom para jogos, telas e várias pessoas). **Automático**: escolhe sozinho |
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
pipeline/highlights.py escolha dos trechos (Claude ou heurística)
pipeline/render.py     vídeo vertical, legendas animadas (ASS) e thumbs
pipeline/jobs.py       fila de processamento
fonts/                 Anton e Montserrat (licença OFL)
```
