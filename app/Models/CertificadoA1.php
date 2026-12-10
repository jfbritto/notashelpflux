<?php

namespace App\Models;

use App\Models\Concerns\PertenceAEmpresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Um certificado A1 enviado pela tela (CertificadoController). O em uso é o
 * sem `substituido_em`; os outros ficam só como histórico, sem o .pfx nem a
 * senha. Quem lê o certificado para assinar é Certificado::ativo().
 */
class CertificadoA1 extends Model
{
    use PertenceAEmpresa;

    protected $table = 'certificados_a1';

    protected $guarded = ['id'];

    // Nunca em array, JSON ou dump: o .pfx e a senha só saem por Certificado.
    protected $hidden = ['pfx', 'senha'];

    protected function casts(): array
    {
        return [
            // O .pfx vai em base64 antes de cifrar (Certificado::guardar).
            'pfx' => 'encrypted',
            'senha' => 'encrypted',
            'valido_de' => 'datetime',
            'valido_ate' => 'datetime',
            'substituido_em' => 'datetime',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeEmUso(Builder $query): void
    {
        $query->whereNull('substituido_em');
    }

    public function enviadoPor()
    {
        return $this->belongsTo(User::class, 'enviado_por');
    }
}
