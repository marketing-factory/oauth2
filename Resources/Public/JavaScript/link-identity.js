/*
 * Backend modules run in an iframe, but identity providers refuse to be shown in one.
 * The link form therefore posts in the background and then sends the whole backend window to the provider.
 * Without JavaScript the form still works, the server then answers with a plain redirect.
 */
document.querySelectorAll('form[data-oauth2-link]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        form.querySelectorAll('button').forEach((button) => { button.disabled = true; });
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const result = await response.json();
            if (typeof result.url !== 'string') {
                throw new Error('Unexpected response');
            }
            // external: leave the backend frame, otherwise: just show the module (with its flash message)
            (result.external ? window.top : window).location.href = result.url;
        } catch (error) {
            form.submit();
        }
    });
});
