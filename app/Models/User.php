<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Concerns\PertenceAEmpresa;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'papel'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PertenceAEmpresa;

    /**
     * O default vive aqui também, e não só na migração.
     *
     * O banco só aplica o dele na hora de gravar, então um User recém
     * instanciado teria `papel` nulo em memória, e qualquer código que lesse o
     * papel antes de recarregar veria nulo em vez de "emissor". Num controle
     * de acesso, ler nulo é decidir errado.
     */
    protected $attributes = ['papel' => 'emissor'];

    /**
     * Os papéis e o que cada um alcança (10/12/2026). O master é o dono da
     * plataforma: todas as notas, o certificado e os usuários. O emissor só
     * emite e só vê as notas que ele mesmo emitiu (Nota::visivelPara). O
     * valor gravado do master segue `admin`, que é o que o Gate e os testes
     * conhecem; "Master" é o nome na tela.
     *
     * @var array<string, array{0: string, 1: string}> papel => [nome, o que pode]
     */
    public const PAPEIS = [
        'admin' => ['Master', 'Tudo: todas as notas, o painel completo, o certificado e os usuários.'],
        'emissor' => ['Emissor', 'Emite notas e vê só as que ele mesmo emitiu.'],
    ];

    public function ehAdmin(): bool
    {
        return $this->papel === 'admin';
    }

    public function rotuloDoPapel(): string
    {
        return self::PAPEIS[$this->papel][0] ?? $this->papel;
    }

    public function estaAtivo(): bool
    {
        return $this->desativado_em === null;
    }

    /** @return HasMany<Nota, $this> */
    public function notasEmitidas(): HasMany
    {
        return $this->hasMany(Nota::class, 'criada_por');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'desativado_em' => 'datetime',
        ];
    }
}
