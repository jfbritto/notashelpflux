<?php

namespace App\Services\Emissor\Nacional;

use App\Models\Empresa;
use App\Models\Nota;
use App\Support\Documento;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;

/**
 * A DPS (Declaração de Prestação de Serviço) que a Sefin Nacional transforma
 * em NFS-e, no leiaute 1.02 (NT 009) ou no 1.01, ainda sem assinatura.
 *
 * Começou no 1.01, mas a produção restrita passou a aceitar só o 1.02 em
 * 07/12/2026 (recusa E1235 no atributo `versao`, primeiro envio de teste em
 * 09/12/2026). A produção tem os dois, o 1.01 com fim ainda por anunciar.
 * O 1.01 é a reserva do E0657 (NacionalEmissor): no 1.02 a retenção que o
 * município parametrizou recusa a nota; no 1.01 ela é só um alerta.
 *
 * É o equivalente do PayloadDaNota para o Portal Nacional, montado a partir
 * do mesmo perfil de config/fiscal.php. As regras do Anexo I que pesam aqui
 * estão na spec (docs/superpowers/specs/2026-12-09-...); as que já custaram
 * alguma coisa estão no método que as aplica.
 */
final class DpsNacional
{
    public const VERSAO = '1.02';

    /** O leiaute de reserva, para a nota que o 1.02 recusa com E0657. */
    public const RESERVA = '1.01';

    public const NAMESPACE = 'http://www.sped.fazenda.gov.br/nfse';

    /** Até 20 caracteres (TSVerAplic). */
    public const APLICATIVO = 'notashelpflux-1';

    /** Fuso das datas da DPS: o do prestador. */
    public const FUSO = 'America/Sao_Paulo';

    /**
     * O id da DPS: "DPS" + município emissor (7) + tipo de inscrição (2 =
     * CNPJ) + CNPJ (14) + série (5) + número (15). É também a chave de
     * idempotência da nota no nacional: a Sefin recusa a mesma DPS duas vezes
     * (E0014), e `GET /dps/{id}` devolve a NFS-e que ela gerou. O município
     * e o CNPJ são os da empresa emitente.
     */
    public static function id(Empresa $empresa, string $serie, int $numero): string
    {
        return 'DPS'
            .$empresa->codigo_municipio
            .'2'
            .str_pad($empresa->cnpj, 14, '0', STR_PAD_LEFT)
            .str_pad($serie, 5, '0', STR_PAD_LEFT)
            .str_pad((string) $numero, 15, '0', STR_PAD_LEFT);
    }

    /**
     * O endereço do tomador vai inteiro ou não vai: o leiaute exige
     * município, CEP, logradouro e bairro juntos (o número sai S/N).
     */
    public static function temEndereco(?string $ibge, ?string $cep, ?string $logradouro, ?string $bairro): bool
    {
        return preg_match('/^\d{7}$/', (string) $ibge) === 1
            && strlen(preg_replace('/\D/', '', (string) $cep)) === 8
            && filled($logradouro)
            && filled($bairro);
    }

    /**
     * @param  int  $ambiente  1 produção, 2 produção restrita (tpAmb)
     */
    public function montar(Nota $nota, string $serie, int $numero, int $ambiente, CarbonInterface $agora, string $versao = self::VERSAO): string
    {
        $perfil = $nota->perfilDeServico();
        $empresa = $nota->empresa;
        $reserva = $versao === self::RESERVA;
        $emissao = $this->emissao($agora);

        $documento = new DOMDocument('1.0', 'UTF-8');
        $dps = $documento->createElementNS(self::NAMESPACE, 'DPS');
        $dps->setAttribute('versao', $versao);
        $documento->appendChild($dps);

        $inf = $this->filho($dps, 'infDPS');
        $inf->setAttribute('Id', self::id($empresa, $serie, $numero));
        $this->filho($inf, 'tpAmb', (string) $ambiente);
        $this->filho($inf, 'dhEmi', $emissao->format('Y-m-d\TH:i:sP'));
        $this->filho($inf, 'verAplic', self::APLICATIVO);
        $this->filho($inf, 'serie', str_pad($serie, 5, '0', STR_PAD_LEFT));
        $this->filho($inf, 'nDPS', (string) $numero);
        $this->filho($inf, 'dCompet', $this->competencia($nota, $emissao));
        $this->filho($inf, 'tpEmit', '1');
        // No 1.02 a finalidade e o destinatário saíram do grupo IBS/CBS.
        if (! $reserva) {
            $this->filho($inf, 'finNFSe', '0');  // NFS-e regular
        }
        $this->filho($inf, 'cLocEmi', $empresa->codigo_municipio);

        $this->prestador($inf, $empresa);
        $this->tomador($inf, $nota);
        if (! $reserva) {
            $this->filho($inf, 'indDest', '0');  // o destinatário é o próprio tomador
        }
        $this->servico($inf, $nota, $perfil, $reserva);
        $this->valores($inf, $nota);
        $this->ibsCbs($inf, $perfil, $reserva);

        return $documento->saveXML();
    }

    /**
     * Um minuto antes de agora: a DPS com `dhEmi` depois do processamento é
     * recusada (E0008), e o relógio do servidor pode estar adiantado em
     * relação ao da Sefin.
     */
    private function emissao(CarbonInterface $agora): CarbonImmutable
    {
        return CarbonImmutable::instance($agora)->setTimezone(self::FUSO)->subMinute();
    }

    /**
     * A competência da nota é um mês (AAAA-MM), e a DPS pede um dia. No mês
     * corrente vai o dia da emissão, como a Notaas fazia (nº 32: competência
     * 08/2026, dCompet 11/08); em mês anterior, o último dia dele. Nunca
     * depois da emissão (E0015), nem quando a competência é de mês futuro.
     */
    private function competencia(Nota $nota, CarbonImmutable $emissao): string
    {
        $ultimoDia = CarbonImmutable::createFromFormat('Y-m', (string) $nota->competencia, self::FUSO)
            ?->endOfMonth()->startOfDay();

        if ($ultimoDia === null || $ultimoDia->greaterThan($emissao)) {
            return $emissao->format('Y-m-d');
        }

        return $ultimoDia->format('Y-m-d');
    }

    /**
     * Só o CNPJ e a situação no Simples. Nome, endereço e inscrição
     * municipal a Sefin tira do cadastro (a NFS-e nº 32 saiu assim), e a
     * situação no Simples precisa bater com o cadastro dele (E0160).
     */
    private function prestador(DOMElement $inf, Empresa $empresa): void
    {
        $prestador = $this->filho($inf, 'prest');
        $this->filho($prestador, 'CNPJ', $empresa->cnpj);
        $regime = $this->filho($prestador, 'regTrib');
        $this->filho($regime, 'opSimpNac', (string) $empresa->op_simp_nac);
        $this->filho($regime, 'regApTribSN', (string) $empresa->reg_ap_trib_sn);
        $this->filho($regime, 'regEspTrib', (string) $empresa->reg_esp_trib);
    }

    private function tomador(DOMElement $inf, Nota $nota): void
    {
        $tomador = $this->filho($inf, 'toma');
        $this->filho($tomador, $nota->tomador_tipo === 'pf' ? 'CPF' : 'CNPJ', Documento::limpar($nota->tomador_documento));
        $this->filho($tomador, 'xNome', $this->texto($nota->tomador_nome, 300));

        // O endereço é opcional na DPS, mas vai inteiro ou não vai: o leiaute
        // exige município, CEP, logradouro, número e bairro juntos. Paciente
        // PF sem endereço (a nº 26) sai sem ele, como no portal: na nutrição
        // o IBS incide no estabelecimento do prestador (cIndOp 030101). No
        // software (100501) incide no endereço do tomador, e a regra 282 do
        // Anexo I o exige quando há tributação de IBS/CBS.
        $cep = preg_replace('/\D/', '', (string) $nota->tomador_cep);
        if (self::temEndereco($nota->tomador_ibge, $nota->tomador_cep, $nota->tomador_logradouro, $nota->tomador_bairro)) {
            $endereco = $this->filho($tomador, 'end');
            $nacional = $this->filho($endereco, 'endNac');
            $this->filho($nacional, 'cMun', (string) $nota->tomador_ibge);
            $this->filho($nacional, 'CEP', $cep);
            $this->filho($endereco, 'xLgr', $this->texto($nota->tomador_logradouro, 255));
            $this->filho($endereco, 'nro', $this->texto($nota->tomador_numero, 60) ?? 'S/N');
            if ($complemento = $this->texto($nota->tomador_complemento, 156)) {
                $this->filho($endereco, 'xCpl', $complemento);
            }
            $this->filho($endereco, 'xBairro', $this->texto($nota->tomador_bairro, 60));
        }

        $email = trim((string) $nota->tomador_email);
        if ($email !== '' && strlen($email) <= 80 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->filho($tomador, 'email', $email);
        }
    }

    /** @param  array<string, mixed>  $perfil */
    private function servico(DOMElement $inf, Nota $nota, array $perfil, bool $reserva): void
    {
        $servico = $this->filho($inf, 'serv');
        $this->filho($this->filho($servico, 'locPrest'), 'cLocPrestacao', (string) $nota->local_prestacao_ibge);

        $codigo = $this->filho($servico, 'cServ');
        $this->filho($codigo, 'cTribNac', $perfil['codigo_tributacao_nacional']);
        // Só dígitos (TSCodNBS). Obrigatório quando vai o grupo IBS/CBS
        // (E0322). No 1.02 vem antes da descrição; no 1.01, depois.
        $nbs = isset($perfil['nbs']) ? preg_replace('/\D/', '', $perfil['nbs']) : null;
        if ($nbs !== null && ! $reserva) {
            $this->filho($codigo, 'cNBS', $nbs);
        }
        $this->filho($codigo, 'xDescServ', $this->texto($nota->descricao, 2000));
        if ($nbs !== null && $reserva) {
            $this->filho($codigo, 'cNBS', $nbs);
        }
    }

    /**
     * O valor e a tributação municipal, SEM a alíquota.
     *
     * ME/EPP que apura pelo Simples, com o convênio do município ativo e o
     * ISS não retido, não pode informar `pAliq` (E0625): a Sefin aplica a do
     * Simples. Os 2,01% do perfil são só da Notaas. E o percentual total de
     * tributos do Simples (Lei 12.741) vai zerado, como na nº 32.
     */
    private function valores(DOMElement $inf, Nota $nota): void
    {
        $valores = $this->filho($inf, 'valores');
        $this->filho($this->filho($valores, 'vServPrest'), 'vServ', number_format((float) $nota->valor, 2, '.', ''));

        $tributos = $this->filho($valores, 'trib');
        $municipal = $this->filho($tributos, 'tribMun');
        $this->filho($municipal, 'tribISSQN', '1');   // operação tributável
        $this->filho($municipal, 'tpRetISSQN', '1');  // não retido
        $this->filho($this->filho($tributos, 'totTrib'), 'pTotTribSN', '0.00');
    }

    /**
     * O grupo da reforma (IBS/CBS), com a tupla do perfil, copiada de nota
     * real do mesmo serviço (config/fiscal.php). Perfil sem a tupla não manda
     * o grupo: o Simples está dispensado de destacar IBS/CBS em 2026.
     *
     * No 1.01 o grupo ainda leva a finalidade e o destinatário, e a tupla vai
     * dentro de `gIBSCBS`: é o desenho da NFS-e nº 56 (Notaas, 10/11/2026),
     * aceita pela Sefin.
     *
     * @param  array<string, mixed>  $perfil
     */
    private function ibsCbs(DOMElement $inf, array $perfil, bool $reserva): void
    {
        if (empty($perfil['ibscbs'])) {
            return;
        }

        // indFinal é o uso ou consumo pessoal do art. 57 da LC 214 (bem
        // comprado pela empresa para uso de sócio ou empregado), e não
        // "consumidor final": 0 também para o paciente pessoa física.
        $grupo = $this->filho($inf, 'IBSCBS');
        if ($reserva) {
            $this->filho($grupo, 'finNFSe', '0');
        }
        $this->filho($grupo, 'indFinal', '0');
        $this->filho($grupo, 'cIndOp', $perfil['ibscbs']['indicador_operacao']);
        if ($reserva) {
            $this->filho($grupo, 'indDest', '0');
        }
        $tributacao = $this->filho($this->filho($grupo, 'valores'), 'trib');
        if ($reserva) {
            $tributacao = $this->filho($tributacao, 'gIBSCBS');
        }
        $this->filho($tributacao, 'CST', $perfil['ibscbs']['cst']);
        $this->filho($tributacao, 'cClassTrib', $perfil['ibscbs']['classificacao_tributaria']);
    }

    /**
     * Sem espaço nas pontas (o TSString do leiaute recusa), sem caractere
     * que o XML não aceita e no tamanho do campo.
     */
    private function texto(?string $valor, int $tamanho): ?string
    {
        $limpo = trim(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string) $valor));

        return $limpo === '' ? null : rtrim(mb_substr($limpo, 0, $tamanho));
    }

    private function filho(DOMElement $pai, string $nome, ?string $texto = null): DOMElement
    {
        $filho = $pai->ownerDocument->createElementNS(self::NAMESPACE, $nome);

        if ($texto !== null) {
            $filho->appendChild($pai->ownerDocument->createTextNode($texto));
        }

        $pai->appendChild($filho);

        return $filho;
    }
}
