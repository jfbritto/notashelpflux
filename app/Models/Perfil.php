<?php

namespace App\Models;

use App\Models\Concerns\PertenceAEmpresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Um perfil de serviço da empresa: os códigos fiscais de um tipo de nota.
 *
 * O código fiscal só sai daqui, nunca do formulário nem do corpo da API: a
 * tela escolhe entre os perfis da empresa, e a API recebe o perfil do
 * cadastro da aplicação. A nota e a aplicação guardam a `chave`, que vale
 * dentro da empresa delas. Até 10/12/2026 os perfis moravam no
 * config/fiscal.php; os três da HelpFlux vieram de lá com os mesmos valores
 * (os gabaritos do EmpresaNaDpsTest seguram as notas iguais).
 *
 * As regras que custaram nota errada:
 *   - A tupla IBS/CBS só entra copiada de uma nota real emitida no portal
 *     para o mesmo serviço e o mesmo prestador (`procedencia` diz qual). A
 *     combinação NBS + indicador + classificação muda de serviço para
 *     serviço, e a Notaas recusa com 400 quando há mais de um enquadramento
 *     e ninguém escolheu. Sem nota real, o perfil fica sem o grupo: um
 *     palpite é pior. A primeira nota de desenvolvimento pela plataforma
 *     (nº 41, 21/10/2026) saiu sem o grupo, diferente da do portal (nº 25).
 *   - A `aliquota` é o ISS (2,01% na HelpFlux), que só a Notaas usa (a DPS
 *     vai sem `pAliq`, E0625). Os 6,00% do Simples Nacional são outro número.
 *   - `local_prestacao_padrao` é só o que a tela sugere. A nota grava o
 *     município escolhido, e o local da prestação não muda onde o ISS e o
 *     IBS são devidos: na nutrição (cIndOp 030101) os dois ficam no
 *     prestador mesmo com atendimento em outra cidade (nº 42, 21/10/2026).
 *   - `exige_endereco_do_tomador`: com o cIndOp 100501 (software e
 *     desenvolvimento) o IBS incide no endereço do tomador, e o portal
 *     recusa a DPS sem ele inteiro (E0239). EmitirNota completa pela Receita
 *     (EnderecoDoTomador).
 *   - `manual` falso tira o perfil da tela: o que sai sozinho a cada
 *     cobrança não fica à mão para alguém emitir em duplicidade.
 */
class Perfil extends Model
{
    use HasFactory, PertenceAEmpresa;

    // O pluralizador do Laravel é inglês: sem isto ele procuraria "perfils".
    protected $table = 'perfis';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'aliquota' => 'decimal:2',
            'manual' => 'boolean',
            'exige_endereco_do_tomador' => 'boolean',
        ];
    }

    /**
     * O perfil de uma chave numa empresa dita, sem depender da empresa atual:
     * a nota e a aplicação sabem a delas, e a fila não tem empresa atual.
     */
    public static function daEmpresa(int $empresa, string $chave): ?self
    {
        return static::withoutGlobalScope('empresa')
            ->where('empresa_id', $empresa)
            ->where('chave', $chave)
            ->first();
    }

    /** Os perfis na ordem em que foram cadastrados, que é a das cores do painel. */
    public function scopeNaOrdem(Builder $query): void
    {
        $query->orderBy('id');
    }

    public function scopeManuais(Builder $query): void
    {
        $query->where('manual', true);
    }

    /** O NBS só com dígitos, como a DPS e a Notaas recebem. */
    public function nbsSemPontos(): ?string
    {
        return $this->nbs !== null ? preg_replace('/\D/', '', $this->nbs) : null;
    }

    public function temIbsCbs(): bool
    {
        return filled($this->ibscbs_cst);
    }
}
