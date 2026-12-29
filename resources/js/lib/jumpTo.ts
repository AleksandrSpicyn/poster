/** Прокручивает страницу к разделу и переносит фокус на его заголовок. */
export function jumpTo(id: string) {
    const heading = document.getElementById(id);
    if (!heading) return;
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    heading.scrollIntoView({ behavior: calm ? 'auto' : 'smooth', block: 'start' });
    heading.focus({ preventScroll: true });
}
