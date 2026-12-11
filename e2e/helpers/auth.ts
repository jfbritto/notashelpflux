import { Page, expect } from '@playwright/test';
import { createHmac } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

/**
 * O segredo do aplicativo autenticador dos usuários do E2E, o mesmo do
 * E2ESeeder::SEGREDO_DOIS_FATORES. Com ele o teste calcula o código como o
 * celular faria (TOTP, RFC 6238: HMAC-SHA1 de intervalos de 30 s).
 */
export const SEGREDO_DOIS_FATORES = 'NOTASE2EHELPFLUXNOTASE2EHELPFLUX';

export const EMISSORA = { email: 'emissora@e2e.test', senha: 'senha-de-e2e' };
export const ADMIN = { email: 'admin@e2e.test', senha: 'senha-de-e2e' };

function base32(segredo: string): Buffer {
  const alfabeto = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const letra of segredo.replace(/[\s=]/g, '').toUpperCase()) {
    const valor = alfabeto.indexOf(letra);
    if (valor < 0) throw new Error(`"${letra}" não é base32`);
    bits += valor.toString(2).padStart(5, '0');
  }
  const bytes: number[] = [];
  for (let i = 0; i + 8 <= bits.length; i += 8) bytes.push(parseInt(bits.slice(i, i + 8), 2));
  return Buffer.from(bytes);
}

export function codigoDoPasso(segredo: string, passo: number): string {
  const contador = Buffer.alloc(8);
  contador.writeBigUInt64BE(BigInt(passo));
  const hmac = createHmac('sha1', base32(segredo)).update(contador).digest();
  const deslocamento = hmac[hmac.length - 1] & 0xf;
  return ((hmac.readUInt32BE(deslocamento) & 0x7fffffff) % 1_000_000).toString().padStart(6, '0');
}

const passoAtual = () => Math.floor(Date.now() / 30_000);

/**
 * A sessão e o último código de cada usuário, guardados entre os testes
 * (o e2e/setup.ts apaga a pasta a cada rodada, junto com o banco). O
 * servidor não aceita o mesmo código duas vezes, e só o deste intervalo de
 * 30 s e o do seguinte: entrar do zero em cada teste faria o E2E esperar o
 * relógio. Então cada usuário passa pelo login inteiro uma vez, e os
 * testes seguintes continuam a sessão dele, como quem volta à aba aberta.
 */
export const PASTA_DAS_SESSOES = join(process.cwd(), 'test-results', 'sessoes-e2e');

type Guardado = { cookies?: Awaited<ReturnType<ReturnType<Page['context']>['cookies']>>; ultimoPasso?: number };

function arquivo(email: string) {
  return join(PASTA_DAS_SESSOES, email.replace(/[^a-z0-9]/gi, '_') + '.json');
}

function ler(email: string): Guardado {
  try {
    return JSON.parse(readFileSync(arquivo(email), 'utf8'));
  } catch {
    return {};
  }
}

function guardar(email: string, dados: Guardado) {
  mkdirSync(PASTA_DAS_SESSOES, { recursive: true });
  writeFileSync(arquivo(email), JSON.stringify({ ...ler(email), ...dados }));
}

/**
 * Digita o código na tela do código, sem repetir um intervalo já usado.
 * Quando o deste e o do seguinte já foram, espera o relógio andar.
 */
export async function digitarCodigo(page: Page, email: string, segredo = SEGREDO_DOIS_FATORES) {
  for (let tentativa = 0; tentativa < 3; tentativa++) {
    let passo = Math.max(passoAtual(), (ler(email).ultimoPasso ?? -1) + 1);
    if (passo > passoAtual() + 1) {
      await page.waitForTimeout((passo - 1) * 30_000 - Date.now() + 500);
      passo = Math.max(passoAtual(), passo);
    }
    guardar(email, { ultimoPasso: passo });

    await page.locator('#codigo').fill(codigoDoPasso(segredo, passo));
    await page.getByRole('button', { name: 'Entrar' }).click();
    await page.waitForLoadState();
    if (!/login\/codigo/.test(page.url())) return;
  }
  throw new Error(`o código de ${email} não entrou`);
}

/** O login inteiro: senha e código do aplicativo. */
export async function fazerLogin(page: Page, usuario: { email: string; senha: string }) {
  await page.goto('/login');
  await page.locator('#email').fill(usuario.email);
  await page.locator('#password').fill(usuario.senha);
  await page.getByRole('button', { name: /entrar|log in/i }).click();
  await expect(page).toHaveURL(/login\/codigo/);
  await digitarCodigo(page, usuario.email);
  await expect(page).toHaveURL(/painel|notas/);
}

/** Entra como o usuário: continua a sessão dele, ou faz o login inteiro. */
export async function entrarComo(page: Page, usuario: { email: string; senha: string }) {
  const { cookies } = ler(usuario.email);
  if (cookies?.length) {
    await page.context().addCookies(cookies);
    await page.goto('/painel');
    if (/painel/.test(page.url())) return;
    await page.context().clearCookies();
  }

  await fazerLogin(page, usuario);
  guardar(usuario.email, { cookies: await page.context().cookies() });
}
