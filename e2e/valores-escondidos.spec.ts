import { test, expect } from '@playwright/test';
import { entrarComo, EMISSORA } from './helpers/auth';

/**
 * O olhinho da coluna Valor: esconde os valores neste navegador, continua
 * escondido depois de recarregar (sem piscar o número) e mostra de novo.
 */
test('o olhinho esconde os valores, lembra a escolha e mostra de novo', async ({ page }) => {
  await entrarComo(page, EMISSORA);
  await page.goto('/notas');

  const valor = page.locator('[data-valor]').first();
  const olho = page.locator('[data-olho-dos-valores]');

  await expect(valor).toContainText(/R\$ \d/, { useInnerText: true });
  await expect(olho).toHaveAttribute('aria-pressed', 'false');

  await olho.click();
  await expect(valor).toHaveText('R$ ••••', { useInnerText: true });
  await expect(olho).toHaveAttribute('aria-pressed', 'true');
  await expect(olho).toHaveAttribute('aria-label', 'Mostrar os valores');

  // Já escondido no HTML antes do Alpine: o número nunca aparece.
  await page.reload();
  await expect(page.locator('html')).toHaveClass(/valores-escondidos/);
  await expect(valor).toHaveText('R$ ••••', { useInnerText: true });
  await expect(page.locator('[data-valor] .valor-real').first()).toBeHidden();

  await olho.click();
  await expect(valor).toContainText(/R\$ \d/, { useInnerText: true });
  await expect(olho).toHaveAttribute('aria-pressed', 'false');
});
