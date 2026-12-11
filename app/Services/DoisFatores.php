<?php

namespace App\Services;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/**
 * A verificação em duas etapas, obrigatória para todos (11/12/2026): depois
 * da senha, o código de seis dígitos do aplicativo autenticador (TOTP, o do
 * Google Authenticator, do 1Password e dos outros), ou um dos códigos de
 * recuperação, que valem uma vez cada.
 *
 * Por que o aplicativo e não um código por e-mail: o e-mail de quem tem a
 * senha costuma ser o mesmo da conta, e o notas não dependia de e-mail para
 * entrar. Desde a aba Empresas, uma senha vazada da plataforma cria o master
 * de qualquer empresa.
 *
 * O passo é o intervalo de 30 s do código. Ele sai do `now()`, e não do
 * relógio do PHP, para os testes poderem andar no tempo.
 */
final class DoisFatores
{
    /** Um intervalo para cada lado: o relógio do celular pode estar 30 s fora. */
    private const JANELA = 1;

    public const CODIGOS_DE_RECUPERACAO = 8;

    /** Onde a sessão guarda a marca do código certo (ExigeDoisFatores). */
    public const CHAVE_DA_SESSAO = 'dois_fatores_marca';

    /** Onde os códigos de recuperação esperam a tela que os mostra, cifrados. */
    public const CODIGOS_NA_SESSAO = 'codigos_de_recuperacao';

    /** Sem 0, O, 1 e I, que se confundem no papel. */
    private const ALFABETO = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** Quem a pessoa vê no aplicativo, ao lado do e-mail. */
    private const EMISSOR = 'Notas HelpFlux';

    public static function novoSegredo(): string
    {
        return (new Google2FA)->generateSecretKey(32);
    }

    /** O endereço que o QR code leva ao aplicativo. */
    public static function endereco(User $usuario, string $segredo): string
    {
        return (new Google2FA)->getQRCodeUrl(self::EMISSOR, $usuario->email, $segredo);
    }

    /**
     * O QR code desenhado aqui, em SVG. Nunca num serviço de fora: o
     * endereço leva o segredo.
     */
    public static function qrCode(User $usuario, string $segredo): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd)))
            ->writeString(self::endereco($usuario, $segredo));

        return trim((string) preg_replace('/^<\?xml[^>]*\?>/', '', $svg));
    }

    /** O segredo em grupos de quatro, para quem digita no aplicativo. */
    public static function segredoLegivel(string $segredo): string
    {
        return trim(chunk_split($segredo, 4, ' '));
    }

    public static function passoAtual(): int
    {
        return intdiv(now()->getTimestamp(), 30);
    }

    /** O código de um passo: o que o aplicativo mostraria naquele intervalo. */
    public static function codigoDoPasso(string $segredo, int $passo): string
    {
        return (new Google2FA)->oathTotp($segredo, $passo);
    }

    /**
     * O passo do código, se ele vale para o segredo agora e é mais novo que
     * o último aceito. Senão, null.
     */
    public static function passoDoCodigo(string $segredo, string $codigo, ?int $ultimoPasso = null): ?int
    {
        $codigo = preg_replace('/\s+/', '', $codigo);

        if (! preg_match('/^\d{6}$/', (string) $codigo)) {
            return null;
        }

        $passo = (new Google2FA)->verifyKeyNewer($segredo, $codigo, $ultimoPasso ?? 0, self::JANELA, self::passoAtual());

        return is_int($passo) ? $passo : null;
    }

    /**
     * Confere o código do aplicativo ou um de recuperação, com a linha do
     * usuário travada: duas requisições com o mesmo código não passam as
     * duas. Devolve como entrou ('aplicativo' ou 'recuperacao'), ou null.
     */
    public static function conferir(User $usuario, string $codigo): ?string
    {
        return DB::transaction(function () use ($usuario, $codigo) {
            $travado = User::query()->whereKey($usuario->getKey())->lockForUpdate()->first();

            if ($travado === null || ! $travado->temDoisFatores()) {
                return null;
            }

            $passo = self::passoDoCodigo($travado->dois_fatores_segredo, $codigo, $travado->dois_fatores_ultimo_passo);
            if ($passo !== null) {
                $travado->forceFill(['dois_fatores_ultimo_passo' => $passo])->save();

                return 'aplicativo';
            }

            $digitado = self::normalizar($codigo);
            $restantes = $travado->dois_fatores_recuperacao ?? [];
            foreach ($restantes as $indice => $guardado) {
                if (strlen($digitado) === 10 && hash_equals((string) $guardado, $digitado)) {
                    unset($restantes[$indice]);
                    $travado->forceFill(['dois_fatores_recuperacao' => array_values($restantes)])->save();

                    return 'recuperacao';
                }
            }

            return null;
        });
    }

    /**
     * Liga o aplicativo, ou troca de aparelho (`$trocando`), depois de
     * conferir um código do segredo novo. Devolve os códigos de recuperação
     * novos, para mostrar uma vez, ou null se o código não confere.
     *
     * Com a linha travada, como o conferir (revisão de 11/12/2026): no
     * clique duplo, o segundo pedido vê o segredo já gravado e o código já
     * usado, e não grava outro jogo de códigos por cima do que a tela
     * mostrou. No primeiro login, quem já ligou por outra sessão não é
     * sobrescrito.
     *
     * @return list<string>|null
     */
    public static function ligar(User $usuario, string $segredo, string $codigo, bool $trocando = false): ?array
    {
        return DB::transaction(function () use ($usuario, $segredo, $codigo, $trocando) {
            $travado = User::query()->whereKey($usuario->getKey())->lockForUpdate()->first();
            if ($travado === null) {
                return null;
            }

            $mesmoSegredo = $travado->temDoisFatores() && hash_equals((string) $travado->dois_fatores_segredo, $segredo);
            if (! $trocando && $travado->temDoisFatores() && ! $mesmoSegredo) {
                return null;
            }

            $passo = self::passoDoCodigo($segredo, $codigo, $mesmoSegredo ? $travado->dois_fatores_ultimo_passo : null);
            if ($passo === null) {
                return null;
            }

            $codigos = self::novosCodigos();

            $travado->forceFill([
                'dois_fatores_segredo' => $segredo,
                'dois_fatores_confirmado_em' => now(),
                'dois_fatores_ultimo_passo' => $passo,
                'dois_fatores_recuperacao' => array_map(self::normalizar(...), $codigos),
            ])->save();

            // Quem chamou segue com o usuário como ficou no banco (a marca
            // da sessão sai dele).
            $usuario->setRawAttributes($travado->getAttributes(), true);

            return $codigos;
        });
    }

    /**
     * Códigos de recuperação novos no lugar dos de antes.
     *
     * @return list<string>
     */
    public static function trocarCodigos(User $usuario): array
    {
        $codigos = self::novosCodigos();
        $usuario->forceFill(['dois_fatores_recuperacao' => array_map(self::normalizar(...), $codigos)])->save();

        return $codigos;
    }

    /**
     * Desliga o segundo fator: no próximo login a pessoa liga de novo, só
     * com a senha. É para quem perdeu o celular e os códigos.
     */
    public static function zerar(User $usuario): void
    {
        $usuario->forceFill([
            'dois_fatores_segredo' => null,
            'dois_fatores_recuperacao' => null,
            'dois_fatores_confirmado_em' => null,
            'dois_fatores_ultimo_passo' => null,
        ])->save();
    }

    /**
     * A marca que a sessão guarda depois do código certo. Sai do segredo
     * cifrado, que muda a cada vez que o aplicativo é ligado, e do hash da
     * senha: trocar de aparelho, zerar ou trocar a senha derruba as outras
     * sessões na tela seguinte (a senha entrou na revisão de 11/12/2026: uma
     * sessão roubada sobrevivia à senha nova). Quem troca a própria senha
     * ganha a marca nova na sessão dele (marcarSessao).
     */
    public static function marca(User $usuario): ?string
    {
        $atributos = $usuario->getAttributes();
        $cifrado = $atributos['dois_fatores_segredo'] ?? null;

        return $cifrado === null || ! $usuario->temDoisFatores()
            ? null
            : hash('sha256', $usuario->getKey().'|'.$cifrado.'|'.($atributos['password'] ?? ''));
    }

    /** A sessão de quem pede segue valendo depois de mudar a própria marca. */
    public static function marcarSessao(Request $request, User $usuario): void
    {
        $request->session()->put(self::CHAVE_DA_SESSAO, self::marca($usuario));
    }

    /**
     * Os códigos de recuperação vão à tela que os mostra pela sessão, que
     * fica no banco: cifrados, como o segredo (revisão de 11/12/2026).
     *
     * @param  list<string>  $codigos
     */
    public static function cifrarCodigos(array $codigos): string
    {
        return Crypt::encrypt($codigos);
    }

    /** @return list<string>|null */
    public static function decifrarCodigos(mixed $cifrados): ?array
    {
        if (! is_string($cifrados)) {
            return null;
        }

        try {
            $codigos = Crypt::decrypt($cifrados);
        } catch (DecryptException) {
            return null;
        }

        return is_array($codigos) && $codigos !== [] ? array_values($codigos) : null;
    }

    /** @return list<string> no formato ABCDE-FGHJK */
    private static function novosCodigos(): array
    {
        $codigos = [];
        for ($i = 0; $i < self::CODIGOS_DE_RECUPERACAO; $i++) {
            $letras = '';
            for ($j = 0; $j < 10; $j++) {
                $letras .= self::ALFABETO[random_int(0, strlen(self::ALFABETO) - 1)];
            }
            $codigos[] = substr($letras, 0, 5).'-'.substr($letras, 5);
        }

        return $codigos;
    }

    private static function normalizar(string $codigo): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $codigo));
    }
}
