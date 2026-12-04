/**
 * Imprimer un ticket sans quitter la page : la page HTML du ticket est chargée dans un
 * cadre caché, puis imprimée depuis ce cadre. Le navigateur applique la largeur du
 * rouleau déclarée par la page (@page).
 */
export function printReceipt(url: string): void {
    const frame = document.createElement('iframe');
    frame.setAttribute('aria-hidden', 'true');
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';

    frame.onload = () => {
        const win = frame.contentWindow;
        if (!win) return;
        // Retiré après l'impression, ou au plus tard une minute après (certains
        // navigateurs n'émettent pas afterprint depuis un cadre).
        const cleanup = () => frame.remove();
        win.addEventListener('afterprint', () => setTimeout(cleanup, 500));
        setTimeout(cleanup, 60_000);
        win.focus();
        win.print();
    };

    frame.src = url;
    document.body.appendChild(frame);
}
