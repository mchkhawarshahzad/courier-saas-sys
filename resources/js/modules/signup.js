// Suggests a web address from the company name and says whether it is free.
export function startSignup() {
    const slug = document.querySelector('[data-slug]');
    if (!slug) return;
    const name = document.querySelector('[data-slug-source]');
    const answer = document.querySelector('[data-slug-answer]');
    let touched = slug.value !== '';
    let request;
    let timer;

    const check = async () => {
        request?.abort();
        answer.className = answer.className.replace(/ (ok|no)\b/g, '');
        if (slug.value.length < 3) { answer.textContent = answer.dataset.hint; return; }
        request = new AbortController();
        try {
            const response = await fetch(`${slug.dataset.slug}?slug=${encodeURIComponent(slug.value)}`, { headers: { Accept: 'application/json' }, signal: request.signal });
            if (!response.ok) return;
            const result = await response.json();
            answer.textContent = result.available ? `${slug.value}.${slug.dataset.domain} is free` : result.message;
            answer.className += result.available ? ' ok' : ' no';
        } catch (e) {
            if (e.name !== 'AbortError') throw e;
        }
    };
    const later = () => { clearTimeout(timer); timer = setTimeout(check, 300); };

    slug.addEventListener('input', () => { touched = true; slug.value = slug.value.toLowerCase().replace(/[^a-z0-9-]/g, ''); later(); });
    name?.addEventListener('input', () => {
        if (touched && slug.value) return;
        touched = false;
        slug.value = name.value.normalize('NFKD').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40);
        later();
    });
    if (slug.value) check();
}
