<?php

namespace App\Models;

use App\Models\Concerns\PertenceAEmpresa;
use App\Services\Emissor\Emissores;
use App\Support\Documento;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Nota extends Model
{
    use HasFactory, PertenceAEmpresa;

    /**
     * Por quanto tempo uma nota sem resposta do emissor ainda é reenviada com
     * a mesma chave. A Notaas não diz por quanto tempo guarda a
     * Idempotency-Key (documentação conferida em 08/12/2026); depois de um
     * dia, reenviar já não tem a garantia de não duplicar, e a nota fica para
     * alguém conferir no painel.
     */
    public const HORAS_PARA_REENVIO = 24;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'emitida_em' => 'datetime',
            // Sem o cast ela chegava como texto, e a reconciliação parava com
            // TypeError em todo cancelamento ainda não confirmado (achado em
            // 08/12/2026), deixando o resto da rodada sem rodar.
            'cancelamento_solicitado_em' => 'datetime',
        ];
    }

    /**
     * Onde conferir ou resolver a nota à mão, fora da plataforma: cada
     * gateway tem o seu (Emissores), e mandar conferir a nota do portal no
     * painel da Notaas é mandar procurar onde ela não está.
     */
    public function painelDoEmissor(): string
    {
        return $this->emissor === 'nacional' ? 'Emissor Nacional (nfse.gov.br)' : 'painel da Notaas';
    }

    /** O gateway da nota como a lista mostra. */
    public function rotuloDoEmissor(): string
    {
        return Emissores::ROTULOS[$this->emissor] ?? ucfirst((string) $this->emissor);
    }

    /**
     * A Idempotency-Key do envio, criada e gravada no primeiro e repetida em
     * todos os seguintes.
     *
     * Gravada ANTES de a requisição sair: se o processo morrer no meio, o
     * reenvio ainda usa a mesma chave. O formato é o que a Notaas aceita
     * (^[A-Za-z0-9_.:-]{8,255}$); o sufixo sorteado evita repetir a chave de
     * outra nota com o mesmo id (um banco recriado, por exemplo), o que a
     * Notaas recusaria com 409.
     */
    public function chaveDeEnvio(): string
    {
        if (blank($this->chave_idempotencia)) {
            $this->update(['chave_idempotencia' => 'notashelpflux-'.$this->id.'-'.Str::lower(Str::random(16))]);
        }

        return $this->chave_idempotencia;
    }

    /**
     * Ficou sem resposta no envio (rede, tempo esgotado, 5xx) e ainda pode
     * ser reenviada: tem a chave do primeiro envio e está dentro da janela.
     */
    public function aguardaReenvio(): bool
    {
        return $this->status === 'processando'
            && blank($this->id_no_emissor)
            && filled($this->chave_idempotencia)
            && $this->created_at?->gte(now()->subHours(self::HORAS_PARA_REENVIO));
    }

    /**
     * As notas de `aguardaReenvio()`, enviadas antes de `$corte`.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAguardandoReenvio(Builder $query, \DateTimeInterface $corte): void
    {
        $query->where('status', 'processando')
            ->whereNull('id_no_emissor')
            ->whereNotNull('chave_idempotencia')
            ->whereBetween('created_at', [now()->subHours(self::HORAS_PARA_REENVIO), $corte]);
    }

    /**
     * O perfil de serviço da nota, na empresa dela, com os códigos de hoje.
     * O que já foi enviado não depende dele: o corpo de cada envio fica
     * gravado em `corpo_enviado`, e o reenvio manda esse.
     *
     * O nome é diferente da coluna `perfil` de propósito: um método `perfil()`
     * convivendo com o atributo `perfil` confunde a leitura e faz o Eloquent
     * tentar resolver relação quando o modelo não está hidratado.
     */
    public function perfilDeServico(): Perfil
    {
        return Perfil::daEmpresa((int) $this->empresa_id, (string) $this->perfil)
            ?? throw new \LogicException("A empresa {$this->empresa_id} não tem o perfil {$this->perfil} da nota {$this->id}.");
    }

    /**
     * O CPF ou CNPJ do tomador com a máscara, para a tela. A coluna guarda o
     * documento sem máscara (Documento::limpar); o que não for CPF nem CNPJ
     * sai como está.
     */
    public function documentoDoTomador(): string
    {
        return Documento::formatar((string) $this->tomador_documento);
    }

    /**
     * O número do DANFSe, para a tela. Número comprido é de nota antiga que a
     * correção de 08/12/2026 não alcançou, e fica de fora.
     */
    public function numeroParaATela(): ?string
    {
        return filled($this->numero) && strlen($this->numero) <= 15 ? $this->numero : null;
    }

    /** A nota numa frase: "nº 60, de 19/11/2026", com a data da lista. */
    public function identificacao(): string
    {
        $numero = $this->numeroParaATela();

        return match (true) {
            $this->status === 'processando' => 'em emissão',
            $numero !== null => 'nº '.$numero,
            default => 'sem número',
        }.', de '.$this->created_at->format('d/m/Y');
    }

    /**
     * O mês de hoje (AAAA-MM), que é o de Brasília. O relógio do servidor é
     * UTC, e nele o mês vira às 21h do último dia.
     */
    public static function mesCorrente(): string
    {
        return now('America/Sao_Paulo')->format('Y-m');
    }

    /** Nota que não espera mais nada do emissor. */
    public function estaFechada(): bool
    {
        return in_array($this->status, ['emitida', 'erro', 'cancelada'], true);
    }

    /**
     * O que vai no fim da referência da nota recusada quando ela é emitida de
     * novo (EmitirDeNovo): a referência original passa para a nota nova, e a
     * recusada fica com esta marca e o próprio id.
     */
    public const MARCA_DA_RECUSADA = '#recusada-';

    /**
     * A nota da API que a prefeitura recusou e ainda pode ser emitida de
     * novo. A manual tem o "Copiar"; a que tem id no emissor não foi
     * recusada (emitir outra seria a nota duas vezes).
     */
    public function podeSerEmitidaDeNovo(): bool
    {
        return $this->status === 'erro'
            && $this->origem !== 'manual'
            && blank($this->id_no_emissor)
            && filled($this->referencia_externa)
            && ! $this->foiEmitidaDeNovo();
    }

    /** A recusada que já cedeu a referência a uma nota nova. */
    public function foiEmitidaDeNovo(): bool
    {
        return str_ends_with((string) $this->referencia_externa, self::MARCA_DA_RECUSADA.$this->id);
    }

    /** A referência que o SaaS mandou, sem a marca de emitida de novo. */
    public function referenciaOriginal(): ?string
    {
        return $this->foiEmitidaDeNovo()
            ? substr($this->referencia_externa, 0, -strlen(self::MARCA_DA_RECUSADA.$this->id))
            : $this->referencia_externa;
    }

    public function autora()
    {
        return $this->belongsTo(User::class, 'criada_por');
    }

    /**
     * As notas que o usuário alcança: o master, todas; o emissor, só as que
     * ele mesmo emitiu na tela (10/12/2026; antes via todas as manuais, de
     * qualquer um). É o único lugar desse recorte: a lista, o painel, o
     * "Copiar", os clientes já atendidos e o Gate `gerir-nota` passam por
     * aqui.
     */
    public function scopeVisivelPara(Builder $query, User $usuario): void
    {
        if (! $usuario->ehAdmin()) {
            $query->where('origem', 'manual')->where('criada_por', $usuario->id);
        }
    }

    public function estaVisivelPara(User $usuario): bool
    {
        return $usuario->ehAdmin() || ($this->origem === 'manual' && $this->criada_por === $usuario->id);
    }
}
