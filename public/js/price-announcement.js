/*
 * Anuncio de ajustes de precios (Gestión de precios).
 * Las páginas públicas se sirven desde caché de archivos: el anuncio se consulta aquí,
 * en vivo, y solo se muestra si hay un ajuste vigente con anuncio web activo.
 * Se cierra con la X y no vuelve a aparecer en la misma sesión salvo que cambie la promoción.
 */
(function () {
    'use strict';

    var ENDPOINT = '/anuncio-precios';
    var STORAGE_KEY = 'price-announcement-dismissed';

    function ready(fn) {
        if (document.readyState !== 'loading') { fn(); }
        else { document.addEventListener('DOMContentLoaded', fn); }
    }

    function esc(value) {
        var div = document.createElement('div');
        div.textContent = value == null ? '' : String(value);
        return div.innerHTML;
    }

    function build(a) {
        var overlay = document.createElement('div');
        overlay.className = 'price-ann-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'false');
        overlay.setAttribute('aria-label', a.title || 'Aviso de precios');

        var sign = a.type === 'descuento' ? '−' : '+';

        var rows = '';
        if (a.reason) { rows += '<p class="price-ann-row"><span>Motivo</span>' + esc(a.reason) + '</p>'; }
        if (a.body) { rows += '<p class="price-ann-body">' + esc(a.body) + '</p>'; }
        rows += '<p class="price-ann-row"><span>Servicios</span>' + esc(a.services) + '</p>';
        rows += '<p class="price-ann-row"><span>Vigencia</span>' + esc(a.period) + '</p>';
        if (a.conditions) { rows += '<p class="price-ann-row price-ann-conditions"><span>Condiciones</span>' + esc(a.conditions) + '</p>'; }

        overlay.innerHTML =
            '<div class="price-ann-card">' +
                '<button type="button" class="price-ann-close" aria-label="Cerrar anuncio">&times;</button>' +
                '<div class="price-ann-head">' +
                    '<strong class="price-ann-percent">' + sign + esc(a.percentage) + '%</strong>' +
                '</div>' +
                '<h3 class="price-ann-title">' + esc(a.title) + '</h3>' +
                rows +
                '<button type="button" class="price-ann-ok">Entendido</button>' +
            '</div>';

        function dismiss() {
            try { sessionStorage.setItem(STORAGE_KEY, a.id + ':' + a.version); } catch (e) { /* sesión no disponible */ }
            overlay.classList.add('is-leaving');
            window.setTimeout(function () { overlay.remove(); }, 220);
        }

        overlay.querySelector('.price-ann-close').addEventListener('click', dismiss);
        overlay.querySelector('.price-ann-ok').addEventListener('click', dismiss);
        overlay.addEventListener('click', function (event) {
            if (event.target === overlay) { dismiss(); }
        });
        document.addEventListener('keydown', function onKey(event) {
            if (event.key === 'Escape' && document.body.contains(overlay)) { dismiss(); }
            if (!document.body.contains(overlay)) { document.removeEventListener('keydown', onKey); }
        });

        document.body.appendChild(overlay);
        window.requestAnimationFrame(function () { overlay.classList.add('is-visible'); });
    }

    function injectStyles() {
        if (document.getElementById('price-ann-styles')) { return; }
        var style = document.createElement('style');
        style.id = 'price-ann-styles';
        style.textContent = [
            // Centrado horizontal y algo por encima del centro vertical en todos los tamaños.
            '.price-ann-overlay { position: fixed; inset: 0; z-index: 1200; display: flex; align-items: center; justify-content: center; padding: 16px 16px 16vh; background: rgba(0,0,0,.45); opacity: 0; transition: opacity .22s ease; }',
            '.price-ann-overlay.is-visible { opacity: 1; }',
            '.price-ann-overlay.is-leaving { opacity: 0; }',
            '.price-ann-card { position: relative; width: min(430px, 100%); max-height: min(78vh, 540px); overflow: auto; background: var(--paper, #f1e9db); border: 1px solid var(--gold, #c9a227); border-radius: 16px; padding: 22px 22px 18px; color: var(--ink, #14110d); box-shadow: 0 18px 50px rgba(0,0,0,.35); transform: translateY(-10px); transition: transform .22s ease; }',
            '.price-ann-overlay.is-visible .price-ann-card { transform: translateY(0); }',
            '.price-ann-close { position: absolute; top: 10px; right: 12px; width: 32px; height: 32px; border: 0; border-radius: 8px; background: transparent; color: var(--ink-muted, #5a5348); font-size: 1.4rem; line-height: 1; cursor: pointer; }',
            '.price-ann-close:hover, .price-ann-close:focus-visible { background: rgba(20,17,13,.08); color: var(--ink, #14110d); }',
            '.price-ann-head { display: flex; align-items: center; gap: 12px; margin-bottom: 8px; }',
            '.price-ann-percent { font-size: 1.9rem; line-height: 1.1; color: var(--gold-ink, #6a4e10); }',
            '.price-ann-title { margin: 0 0 10px; font-size: 1.05rem; line-height: 1.35; color: var(--ink, #14110d); }',
            '.price-ann-row { margin: 0 0 6px; font-size: .86rem; color: var(--ink-muted, #5a5348); }',
            '.price-ann-row span { display: inline-block; min-width: 84px; font-weight: 700; color: var(--ink, #14110d); }',
            '.price-ann-body { margin: 0 0 10px; font-size: .9rem; color: var(--ink, #14110d); }',
            '.price-ann-conditions { font-size: .78rem; }',
            '.price-ann-ok { margin-top: 12px; width: 100%; padding: 10px 14px; border: 0; border-radius: 10px; background: var(--gold, #c9a227); color: var(--ink, #14110d); font-weight: 700; cursor: pointer; }',
            '.price-ann-ok:hover, .price-ann-ok:focus-visible { filter: brightness(1.08); }',
            '@media (prefers-reduced-motion: reduce) { .price-ann-overlay, .price-ann-card { transition: none; } }'
        ].join('\n');
        document.head.appendChild(style);
    }

    ready(function () {
        var dismissed = null;
        try { dismissed = sessionStorage.getItem(STORAGE_KEY); } catch (e) { /* sesión no disponible */ }

        fetch(ENDPOINT, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (response) { return response.ok ? response.json() : null; })
            .then(function (data) {
                if (!data || !data.announcement) { return; }
                var a = data.announcement;
                if (dismissed === a.id + ':' + a.version) { return; }
                injectStyles();
                build(a);
            })
            .catch(function () { /* sin anuncio si el endpoint no responde */ });
    });
})();