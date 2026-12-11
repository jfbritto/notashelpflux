import { test, expect } from '@playwright/test';
import { codigoDoPasso, digitarCodigo } from './helpers/auth';

const NOVATA = { email: 'novata@e2e.test', senha: 'senha-de-e2e' };

/**
 * O primeiro login de quem ainda não ligou o aplicativo autenticador: o QR
 * code, a chave para digitar, o código errado, os códigos de recuperação uma
 * vez só, e depois entrar com um deles no lugar do celular.
 */
test('o primeiro login liga o aplicativo e o código de recuperação entra no lugar do celular', async ({ page }) => {
  await page.goto('/login');
  await page.locator('#email').fill(NOVATA.email);
  await page.locator('#password').fill(NOVATA.senha);
  await page.getByRole('button', { name: 'Entrar' }).click();

  await expect(page).toHaveURL(/login\/dois-fatores/);
  await expect(page.locator('[data-qr-code] svg')).toBeVisible();
  const segredo = (await page.locator('[data-segredo]').innerText()).replace(/\s/g, '');
  expect(segredo).toMatch(/^[A-Z2-7]{32}$/);

  await page.locator('#codigo').fill('000000');
  await page.getByRole('button', { name: 'Ligar e entrar' }).click();
  await expect(page.getByText('Esse código não confere.')).toBeVisible();

  await page.locator('#codigo').fill(codigoDoPasso(segredo, Math.floor(Date.now() / 30_000)));
  await page.getByRole('button', { name: 'Ligar e entrar' }).click();

  await expect(page).toHaveURL(/dois-fatores\/codigos/);
  const codigos = page.locator('[data-codigos-de-recuperacao] li');
  await expect(codigos).toHaveCount(8);
  const recuperacao = (await codigos.first().innerText()).trim();
  await page.getByRole('link', { name: 'Já guardei, continuar' }).click();
  await expect(page).toHaveURL(/painel/);

  // Sai e entra sem o celular, com um código de recuperação.
  await page.locator('form[action$="/logout"]').first().evaluate((form) => (form as HTMLFormElement).submit());
  await expect(page).not.toHaveURL(/painel/);
  await page.goto('/login');
  await page.locator('#email').fill(NOVATA.email);
  await page.locator('#password').fill(NOVATA.senha);
  await page.getByRole('button', { name: 'Entrar' }).click();
  await expect(page).toHaveURL(/login\/codigo/);
  await page.locator('#codigo').fill(recuperacao);
  await page.getByRole('button', { name: 'Entrar' }).click();

  await expect(page).toHaveURL(/painel/);
  await expect(page.locator('[data-aviso-de-acesso]')).toContainText('sobram 7');

  // O perfil mostra o histórico.
  await page.goto('/profile');
  await expect(page.locator('[data-acessos]')).toContainText('Entrou com um código de recuperação');
  await expect(page.locator('[data-acessos]')).toContainText('Ligou o aplicativo autenticador');
});

test('quem já ligou entra com o código do aplicativo', async ({ page }) => {
  await page.goto('/login');
  // Sem "lembrar de mim": o cookie dele entraria sem o código.
  await expect(page.locator('#remember_me')).toHaveCount(0);
  await page.locator('#email').fill('admin@e2e.test');
  await page.locator('#password').fill('senha-de-e2e');
  await page.getByRole('button', { name: 'Entrar' }).click();
  await expect(page).toHaveURL(/login\/codigo/);

  await digitarCodigo(page, 'admin@e2e.test');
  await expect(page).toHaveURL(/painel/);
});
