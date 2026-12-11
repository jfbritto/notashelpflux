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
#[Hidden(['password', 'remember_token', 'dois_fatores_segredo', 'dois_fatores_recuperacao'])]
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

    /**
     * A equipe da HelpFlux que cadastra empresas, perfis e o primeiro master
     * de cada uma (multiempresa, decisão 7). É uma marca fora do Fillable:
     * só o comando `usuario:plataforma` a liga. Vale só para master ativo
     * da HelpFlux: a aba alcança a HelpFlux também (os perfis dela), e um
     * emissor com a marca passaria a mexer no que o papel dele não alcança.
     * Tirar o master ou desativar tira a plataforma junto.
     *
     * A plataforma não vê as notas dos clientes (11/12/2026, a proposta do
     * desenho): as telas dela mostram empresa, perfis e usuários, e as notas
     * de quem é da plataforma continuam as da HelpFlux.
     */
    public function ehDaPlataforma(): bool
    {
        return $this->plataforma === true
            && (int) $this->empresa_id === Empresa::PRINCIPAL
            && $this->ehAdmin()
            && $this->estaAtivo();
    }

    public function rotuloDoPapel(): string
    {
        return self::PAPEIS[$this->papel][0] ?? $this->papel;
    }

    public function estaAtivo(): bool
    {
        return $this->desativado_em === null;
    }

    /**
     * O aplicativo autenticador ligado e conferido (11/12/2026). Sem ele, o
     * login só termina depois de ligar.
     */
    public function temDoisFatores(): bool
    {
        return $this->dois_fatores_confirmado_em !== null && ($this->getAttributes()['dois_fatores_segredo'] ?? null) !== null;
    }

    /** @return HasMany<Acesso, $this> */
    public function acessos(): HasMany
    {
        return $this->hasMany(Acesso::class);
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
            'plataforma' => 'boolean',
            // Cifrados com o APP_KEY, como o certificado A1: o banco sozinho
            // não gera um código.
            'dois_fatores_segredo' => 'encrypted',
            'dois_fatores_recuperacao' => 'encrypted:array',
            'dois_fatores_confirmado_em' => 'datetime',
            'dois_fatores_ultimo_passo' => 'integer',
        ];
    }
}
