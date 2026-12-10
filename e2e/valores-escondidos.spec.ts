import { test, expect } from '@playwright/test';
import { entrarComo, ADMIN } from './helpers/auth';

/**
 * O olhinho do topo: esconde os valores em todas as telas (lista, painel e o
 * contador da Notaas) neste navegador, continua escondido depois de
 * recarregar, sem piscar o número, e mostra de novo.
 */
test('o olhinho esconde os valores em todas as telas, lembra a escolha e mostra de novo', async ({ page }) => {
  await entrarComo(page, ADMIN);
  await page.goto('/notas');

  const valor = page.locator('[data-valor]').first();
  const olho = page.locator('[data-olho-dos-valores]');
  const contador = page.locator('[data-contador-do-mes]');

  await expect(valor).toContainText(/R\$ \d/, { useInnerText: true });
  await expect(contador).toBeVisible();
  await expect(olho).toHaveAttribute('aria-pressed', 'false');

  await olho.click();
  await expect(valor).toHaveText('R$ ••••', { useInnerText: true });
  await expect(contador).toBeHidden();
  await expect(olho).toHaveAttribute('aria-pressed', 'true');
  await expect(olho).toHaveAttribute('aria-label', 'Mostrar os valores');

  // Já escondido no HTML antes do JavaScript: o número nunca aparece.
  await page.reload();
  await expect(page.locator('html')).toHaveClass(/valores-escondidos/);
  await expect(valor).toHaveText('R$ ••••', { useInnerText: true });
  await expect(page.locator('[data-valor] .valor-real').first()).toBeHidden();
  await expect(olho).toHaveAttribute('aria-pressed', 'true');

  // No painel também.
  await page.goto('/painel');
  await expect(page.locator('[data-kpi="emitido"]')).toContainText('R$ ••••', { useInnerText: true });
  await expect(page.locator('[data-kpi="emitido"] .valor-real').first()).toBeHidden();

  await olho.click();
  await expect(page.locator('[data-kpi="emitido"]')).toContainText(/R\$ \d/, { useInnerText: true });
  await expect(olho).toHaveAttribute('aria-pressed', 'false');
});
