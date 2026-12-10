

import Alpine from 'alpinejs';

/*
 * O olhinho (10/12/2026): esconde os valores em reais em todas as telas,
 * neste navegador. A classe no <html> é a fonte da verdade (o <head> do
 * layout a põe antes do primeiro desenho); aqui só se troca, guarda e diz
 * aos leitores de tela em que estado o botão está.
 */
const CHAVE_DOS_VALORES = 'notas:valores-escondidos';

function sincronizarOlhos() {
    const escondidos = document.documentElement.classList.contains('valores-escondidos');
    document.querySelectorAll('[data-olho-dos-valores]').forEach((botao) => {
        const rotulo = escondidos ? 'Mostrar os valores' : 'Esconder os valores';
        botao.setAttribute('aria-pressed', escondidos ? 'true' : 'false');
        botao.setAttribute('aria-label', rotulo);
        botao.setAttribute('title', rotulo);
    });
}

window.alternarValores = () => {
    const escondidos = document.documentElement.classList.toggle('valores-escondidos');
    localStorage.setItem(CHAVE_DOS_VALORES, escondidos ? '1' : '0');
    sincronizarOlhos();
};

document.addEventListener('DOMContentLoaded', sincronizarOlhos);

window.Alpine = Alpine;

Alpine.start();
