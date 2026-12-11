import { test, expect, Page } from '@playwright/test';
import { entrarComo, ADMIN } from './helpers/auth';

const PLATAFORMA = { email: 'plataforma@e2e.test', senha: 'senha-de-e2e' };

/** A aba pede a senha de novo (password.confirm), como a do certificado. */
async function abrirEmpresas(page: Page) {
  await page.getByRole('link', { name: 'Empresas' }).first().click();
  await page.locator('#password').fill(PLATAFORMA.senha);
  await page.getByRole('button', { name: /confirmar|confirm/i }).click();
  await expect(page).toHaveURL(/plataforma\/empresas/);
}

/**
 * A aba Empresas, da plataforma: a lista, a empresa cliente com o que falta
 * para a primeira nota, e o cadastro de uma empresa nova. O E2E roda sem o
 * certificado da HelpFlux, então o convênio não se confere e o cadastro
 * volta com o aviso, sem perder o que foi digitado: nenhuma requisição sai
 * para o ADN.
 */
test('a plataforma vê as empresas e o cadastro confere o convênio', async ({ page }) => {
  await entrarComo(page, PLATAFORMA);
  await abrirEmpresas(page);

  await expect(page.locator('[data-empresa]')).toHaveCount(2);
  await page.locator('[data-empresa="11444777000161"]').getByRole('link', { name: 'Abrir' }).click();
  await expect(page.getByText('Para a primeira nota')).toBeVisible();
  await expect(page.getByText('Nenhum perfil ainda.')).toBeVisible();

  await page.goto('/plataforma/empresas/nova');
  await page.route('**/consultas/cnpj/*', (rota) => rota.fulfill({
    json: { nome: 'IPEAZUL CONSULTORIA LTDA', cidade: 'SANTA MARIA DE JETIBA', ibge: '3204559', cep: '29645000', situacao: 'ATIVA' },
  }));
  await page.route('**/consultas/cep/*', (rota) => rota.fulfill({
    json: { cidade: 'Santa Maria de Jetibá', uf: 'ES', ibge: '3204559' },
  }));

  await page.locator('#cnpj').fill('11.222.333/0001-81');
  await page.getByRole('button', { name: 'Buscar na Receita' }).click();
  await expect(page.locator('#razao_social')).toHaveValue('IPEAZUL CONSULTORIA LTDA');
  await expect(page.locator('#nome_municipio')).toHaveValue('Santa Maria de Jetibá');
  await expect(page.locator('#codigo_municipio')).toHaveValue('3204559');

  await page.locator('#nome').fill('Ipeazul');
  await page.locator('#serie_dps').fill('42');
  await page.getByLabel(/Confirmei que a empresa é ME ou EPP/).check();
  await page.getByRole('button', { name: 'Cadastrar empresa' }).click();

  await expect(page.getByText(/Não deu para conferir o convênio do município agora/)).toBeVisible();
  await expect(page.locator('#razao_social')).toHaveValue('IPEAZUL CONSULTORIA LTDA');
  await expect(page.locator('#codigo_municipio')).toHaveValue('3204559');
});

test('quem não é da plataforma não vê a aba Empresas', async ({ page }) => {
  await entrarComo(page, ADMIN);
  await expect(page.getByRole('link', { name: 'Usuários' }).first()).toBeVisible();
  await expect(page.getByRole('link', { name: 'Empresas' })).toHaveCount(0);
});
