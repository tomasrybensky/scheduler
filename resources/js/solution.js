// Code tabs on the solution page; everything else is static.
document.querySelectorAll('[data-tabs]').forEach((root) => {
    root.querySelectorAll('[data-tab]').forEach((button) => {
        button.addEventListener('click', () => {
            root.querySelectorAll('[data-tab]').forEach((other) => other.classList.toggle('on', other === button));
            root.querySelectorAll('[data-pane]').forEach((pane) => {
                pane.hidden = pane.dataset.pane !== button.dataset.tab;
            });
        });
    });
});
