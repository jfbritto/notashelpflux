<?php

namespace App\Models\Concerns;

use App\Models\Empresa;
use App\Support\EmpresaAtual;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O que é de uma empresa só (multiempresa, decisão 9): o isolamento não
 * depende de lembrar.
 *
 * Toda consulta do modelo filtra pela empresa atual (EmpresaAtual), e o
 * registro novo nasce nela. Criar fora de uma sessão ou da API (um comando)
 * exige dizer a empresa antes; criar para outra empresa de dentro de uma
 * sessão é recusado. Sem empresa atual, a consulta não filtra: é a fila e a
 * reconciliação, que trabalham nota a nota.
 */
trait PertenceAEmpresa
{
    public static function bootPertenceAEmpresa(): void
    {
        static::addGlobalScope('empresa', function (Builder $query) {
            if (($empresa = EmpresaAtual::id()) !== null) {
                $query->where($query->qualifyColumn('empresa_id'), $empresa);
            }
        });

        static::creating(function (Model $modelo) {
            $atual = EmpresaAtual::id();
            $modelo->empresa_id ??= $atual
                ?? throw new \LogicException(class_basename($modelo).' sem empresa: um comando diz a empresa com EmpresaAtual::fixar.');

            if ($atual !== null && (int) $modelo->empresa_id !== $atual) {
                throw new \LogicException(class_basename($modelo).' de outra empresa criado de dentro da empresa '.$atual.'.');
            }
        });
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
