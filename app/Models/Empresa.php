<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\QueryException;

/**
 * O emitente: um CNPJ, uma empresa (multiempresa, decisão 1). A HelpFlux é a
 * nº 1, criada pela migração com os valores que o config/fiscal.php tinha.
 *
 * Notas, usuários, aplicações e certificados pertencem a uma empresa
 * (PertenceAEmpresa), e quem usa o sistema só alcança os da própria
 * (EmpresaAtual).
 */
class Empresa extends Model
{
    use HasFactory;

    /** A HelpFlux. */
    public const PRINCIPAL = 1;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'op_simp_nac' => 'integer',
            'reg_ap_trib_sn' => 'integer',
            'reg_esp_trib' => 'integer',
        ];
    }

    /**
     * A HelpFlux. Para o que é dela como dona da plataforma; o que é de cada
     * empresa usa a da nota ou a de quem está usando o sistema.
     */
    public static function principal(): self
    {
        return static::findOrFail(self::PRINCIPAL);
    }

    /**
     * A HelpFlux mesmo sem banco. Os comandos do certificado
     * (nacional:certificado e nacional:testar) rodam num Mac sem MySQL
     * (PR #24), e aí ela sai dos valores do config/fiscal.php, os mesmos de
     * que a migração a criou. É o único lugar de app/ que lê `prestador`.
     */
    public static function principalMesmoSemBanco(): self
    {
        try {
            return static::principal();
        } catch (QueryException) {
            return static::principalDoConfig();
        }
    }

    /**
     * A empresa de um comando (--empresa). A HelpFlux vale mesmo sem banco;
     * as outras só existem nele.
     */
    public static function doComando(int $id): self
    {
        return $id === self::PRINCIPAL ? static::principalMesmoSemBanco() : static::findOrFail($id);
    }

    /** A HelpFlux montada do config/fiscal.php, sem ir ao banco. */
    public static function principalDoConfig(): self
    {
        $prestador = config('fiscal.prestador');

        return (new static)->forceFill([
            'id' => self::PRINCIPAL,
            'nome' => 'HelpFlux',
            'cnpj' => (string) $prestador['cnpj'],
            'razao_social' => (string) $prestador['razao_social'],
            'codigo_municipio' => (string) $prestador['codigo_municipio'],
            'nome_municipio' => (string) $prestador['nome_municipio'],
            'op_simp_nac' => (int) $prestador['simples_nacional']['op_simp_nac'],
            'reg_ap_trib_sn' => (int) $prestador['simples_nacional']['reg_ap_trib_sn'],
            'reg_esp_trib' => (int) $prestador['simples_nacional']['reg_esp_trib'],
            'serie_dps' => str_pad((string) config('fiscal.nacional.serie'), 5, '0', STR_PAD_LEFT),
        ]);
    }

    public function notas(): HasMany
    {
        return $this->hasMany(Nota::class);
    }

    public function usuarios(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function perfis(): HasMany
    {
        return $this->hasMany(Perfil::class);
    }

    /**
     * Já emitiu (ou tentou emitir) alguma nota. Daí em diante a tela não
     * troca o CNPJ, o município nem a série: o CNPJ é o autor do
     * cancelamento das notas que já saíram (PedidoDeCancelamento) e acha a
     * empresa pela chave de acesso, e os três estão no id das DPS emitidas.
     * Empresa que mudou de CNPJ é outra empresa (decisão 1).
     */
    public function temNotas(): bool
    {
        return Nota::withoutGlobalScope('empresa')->where('empresa_id', $this->id)->exists();
    }

    /** Tem ou já teve certificado pela tela: o CNPJ dele foi conferido contra o desta empresa. */
    public function temCertificadoEnviado(): bool
    {
        return CertificadoA1::withoutGlobalScope('empresa')->where('empresa_id', $this->id)->exists();
    }
}
