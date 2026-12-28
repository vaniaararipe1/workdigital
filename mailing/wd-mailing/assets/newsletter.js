document.querySelectorAll('.wdm-news').forEach((form) => {
  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const retorno = form.querySelector('.wdm-news-retorno');
    const botao = form.querySelector('button');
    botao.disabled = true;
    retorno.textContent = 'Enviando…';
    try {
      const r = await fetch(form.dataset.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(Object.fromEntries(new FormData(form))),
      });
      const j = await r.json();
      retorno.textContent = r.ok ? j.mensagem : j.message;
      if (r.ok) {
        form.reset();
        window.dataLayer && window.dataLayer.push({ event: 'wd_newsletter' });
      }
    } catch (e) {
      retorno.textContent = 'Não foi possível cadastrar. Confira sua conexão e tente de novo.';
    }
    botao.disabled = false;
  });
});
