import { test, expect, Page } from '@playwright/test';
import { entrarComo, ADMIN } from './helpers/auth';

/**
 * A nota mensal (15/12/2026): copiar a do mês passado, ou achar o cliente já
 * atendido no formulário. A semente é a "Cliente Mensal Ltda", do E2ESeeder.
 */
const mesAtual = new Intl.DateTimeFormat('pt-BR', { month: '2-digit', year: 'numeric', timeZone: 'America/Sao_Paulo' }).format(new Date());

// Só as da lista de clientes: as siglas do campo UF também são "option".
const opcoesDeCliente = (page: Page) => page.locator('#clientes_ja_atendidos').getByRole('option');

test.describe('nota mensal', () => {
  test.beforeEach(async ({ page }) => {
    await page.route('**/consultas/cep/**', (route) => route.fulfill({ status: 204 }));
    await page.route('**/consultas/cnpj/**', (route) => route.fulfill({ status: 204 }));
    await entrarComo(page, ADMIN);
  });

  test('a busca acha o cliente e preenche só os dados dele', async ({ page }) => {
    await page.goto('/notas/nova');
    await page.locator('#descricao').fill('Texto que já estava na tela');
    await page.locator('#busca_de_cliente').fill('11.444.777');

    const opcoes = opcoesDeCliente(page);
    await expect(opcoes).toHaveCount(1);
    await expect(opcoes.first()).toContainText('Cliente Mensal Ltda');
    await expect(opcoes.first()).toContainText('nota nº 60');
    await page.locator('#busca_de_cliente').press('Enter');

    // O Enter escolhe o cliente, e não envia o formulário.
    await expect(page).toHaveURL(/\/notas\/nova$/);
    await expect(page.locator('#tomador_nome')).toHaveValue('Cliente Mensal Ltda');
    await expect(page.locator('#tomador_documento')).toHaveValue('11.444.777/0001-61');
    await expect(page.locator('#tomador_cep')).toHaveValue('29055-450');
    await expect(page.locator('#tomador_complemento')).toHaveValue('Sala 12');
    await expect(page.locator('#tomador_uf')).toHaveValue('ES');
    await expect(page.locator('#local_prestacao_nome')).toHaveValue('Vitória');
    await expect(page.locator('#descricao')).toHaveValue('Texto que já estava na tela');
    await expect(page.locator('#valor')).toHaveValue('');

    // O resto da última nota vem pelo atalho.
    await page.getByRole('link', { name: 'Copiar também o serviço, a descrição e o valor' }).click();
    await expect(page.locator('#valor')).toHaveValue('1.234,56');
    await expect(page.locator('#descricao')).toHaveValue(`Desenvolvimento de sistemas, ${mesAtual}`);
  });

  test('sem cliente achado, avisa e o Enter não envia a nota', async ({ page }) => {
    await page.goto('/notas/nova');
    await page.locator('#busca_de_cliente').fill('ninguém com este nome');
    await expect(page.getByText('Nenhum cliente com esse nome ou documento')).toBeVisible();
    await page.locator('#busca_de_cliente').press('Enter');
    await expect(page).toHaveURL(/\/notas\/nova$/);
    await expect(page.getByText(/é obrigatóri/)).toHaveCount(0);
  });

  /** A Receita que demorou não grava outro cliente por cima do escolhido. */
  test('a consulta atrasada não troca o cliente escolhido', async ({ page }) => {
    let responder = () => {};
    const espera = new Promise<void>((resolve) => (responder = resolve));
    await page.route('**/consultas/cnpj/**', async (route) => {
      await espera;
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ nome: 'RECEITA ATRASADA LTDA', situacao: 'ATIVA' }) });
    });

    await page.goto('/notas/nova');
    // O mesmo CNPJ do cliente: só o documento na tela não denuncia a demora.
    await page.locator('#tomador_documento').fill('11.444.777/0001-61');
    await page.locator('#busca_de_cliente').fill('mensal');
    await opcoesDeCliente(page).first().click();
    const resposta = page.waitForResponse('**/consultas/cnpj/**');
    responder();
    await (await resposta).finished();

    await expect(page.getByText('Buscando a empresa na Receita Federal')).toBeHidden();
    await expect(page.locator('#tomador_nome')).toHaveValue('Cliente Mensal Ltda');
  });

  test('copia a nota do mês passado e avisa na segunda', async ({ page }) => {
    await page.goto('/notas');
    await page.getByRole('row', { name: /Cliente Mensal Ltda/ }).getByRole('link', { name: 'Copiar' }).click();

    await expect(page.getByText('Cópia da nota de Cliente Mensal Ltda')).toBeVisible();
    await expect(page.locator('[data-trocas-de-mes]')).toContainText(`por "${mesAtual}"`);
    await expect(page.locator('#descricao')).toHaveValue(`Desenvolvimento de sistemas, ${mesAtual}`);
    await expect(page.locator('[data-aviso-do-mes]')).toBeHidden();
    await page.getByRole('button', { name: 'Emitir nota' }).click();
    await expect(page).toHaveURL(/\/notas$/);
    await expect(page.getByRole('row', { name: /Cliente Mensal Ltda/ })).toHaveCount(2);

    // Agora há uma deste mês: avisa no mesmo serviço, e só nele.
    await page.goto('/notas/nova');
    await page.locator('#busca_de_cliente').fill('mensal');
    await opcoesDeCliente(page).first().click();
    await expect(page.locator('[data-aviso-do-mes]')).toBeHidden();
    await page.getByRole('button', { name: 'Desenvolvimento de sistemas' }).click();
    await expect(page.locator('[data-aviso-do-mes]')).toContainText('Este cliente já tem nota deste serviço neste mês');
  });
});
