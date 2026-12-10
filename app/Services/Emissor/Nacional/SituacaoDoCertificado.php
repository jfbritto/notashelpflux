<?php

namespace App\Services\Emissor\Nacional;

use App\Models\Empresa;
use Illuminate\Support\Facades\Cache;

/**
 * Como está o certificado A1 de uma empresa, para quem precisa avisar: a
 * faixa do admin em todas as telas, a aba Certificado, o e-mail diário e o
 * `nacional:certificado`. Um lugar só, para os quatro não divergirem.
 *
 * O A1 vale um ano e vence sem barulho. Sem ele o Portal Nacional para: a
 * nota nova sai com erro e o SaaS recebe `nota.erro`. Só importa com o
 * portal em uso, como padrão das notas novas ou como escolha da tela (o que
 * existe quando há certificado).
 */
final class SituacaoDoCertificado
{
    public const EM_DIA = 'em_dia';

    /** Dentro de `dias_de_aviso_do_certificado`. */
    public const VENCENDO = 'vencendo';

    /** A sete dias ou menos. */
    public const URGENTE = 'urgente';

    public const VENCIDO = 'vencido';

    /** Configurado, mas não abre (senha, arquivo, APP_KEY) ou é de outro CNPJ. */
    public const COM_PROBLEMA = 'com_problema';

    /** Portal fora de uso: nada a avisar. */
    public const FORA_DE_USO = 'fora_de_uso';

    public const DIAS_DE_URGENCIA = 7;

    private const CACHE = 'aviso-do-certificado:';

    private function __construct(
        public readonly Empresa $empresa,
        public readonly string $estado,
        public readonly ?Certificado $certificado = null,
        public readonly ?string $problema = null,
    ) {}

    public static function da(Empresa $empresa): self
    {
        if (config('fiscal.emissor') !== 'nacional' && ! Certificado::configurado($empresa)) {
            return new self($empresa, self::FORA_DE_USO);
        }

        try {
            $certificado = Certificado::ativo($empresa);
        } catch (CertificadoIndisponivel $e) {
            return new self($empresa, self::COM_PROBLEMA, problema: $e->getMessage());
        }

        if ($certificado->cnpj() !== $empresa->cnpj) {
            return new self($empresa, self::COM_PROBLEMA, $certificado, 'O certificado A1 em uso é de outro CNPJ, e não do da empresa.');
        }

        $dias = $certificado->diasParaVencer();

        return new self($empresa, match (true) {
            $certificado->vencido() => self::VENCIDO,
            $dias <= self::DIAS_DE_URGENCIA => self::URGENTE,
            $dias <= (int) config('fiscal.nacional.dias_de_aviso_do_certificado') => self::VENCENDO,
            default => self::EM_DIA,
        }, $certificado);
    }

    /**
     * O aviso da faixa do admin, de hora em hora e não a cada página: abrir
     * o .pfx custa. A troca pela tela limpa (esquecer). Um por empresa: o
     * aviso de uma não aparece para a outra.
     *
     * @return array{texto: string, grave: bool}|null grave: vencido, com problema ou a 7 dias
     */
    public static function avisoEmCache(Empresa $empresa): ?array
    {
        return Cache::remember(self::CACHE.$empresa->id, now()->addHour(), function () use ($empresa) {
            $situacao = self::da($empresa);
            $texto = $situacao->aviso();

            return $texto === null ? [] : ['texto' => $texto, 'grave' => $situacao->grave()];
        }) ?: null;
    }

    public function grave(): bool
    {
        return in_array($this->estado, [self::URGENTE, self::VENCIDO, self::COM_PROBLEMA], true);
    }

    public static function esquecer(Empresa $empresa): void
    {
        Cache::forget(self::CACHE.$empresa->id);
    }

    public function pedeAtencao(): bool
    {
        return in_array($this->estado, [self::VENCENDO, self::URGENTE, self::VENCIDO, self::COM_PROBLEMA], true);
    }

    /** A frase do aviso; nula quando não há o que avisar. */
    public function aviso(): ?string
    {
        if ($this->estado === self::COM_PROBLEMA) {
            return 'O Portal Nacional não está emitindo: '.$this->problema;
        }

        if (! $this->pedeAtencao() || $this->certificado === null) {
            return null;
        }

        $vence = $this->certificado->validoAte()->setTimezone('America/Sao_Paulo')->format('d/m/Y');
        $dias = $this->certificado->diasParaVencer();

        return match (true) {
            $this->estado === self::VENCIDO => "O certificado A1 venceu em {$vence}. O Portal Nacional não emite até um novo ser enviado na aba Certificado.",
            $dias === 0 => "O certificado A1 vence hoje ({$vence}). Envie o novo na aba Certificado.",
            default => "O certificado A1 vence em {$vence} (".($dias === 1 ? 'falta 1 dia' : "faltam {$dias} dias").'). Envie o novo na aba Certificado antes disso.',
        };
    }
}
