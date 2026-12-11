<?php

return [
    /*
     * O gateway das notas NOVAS: 'notaas' ou 'nacional' (o Portal Nacional,
     * direto, desde 09/12/2026). Cada nota grava o seu em `notas.emissor`, e
     * consulta, reenvio e cancelamento passam sempre por ele: trocar esta
     * variável não muda o gateway de nota que já existe.
     *
     * 'fake' vence tudo, inclusive o gateway gravado na nota: é o emissor
     * falso de teste e do E2E. Teste que emite nota de verdade é problema
     * fiscal, não bug. O falso é forçado no phpunit.xml, no docker-compose e
     * no ambiente de E2E, e chave e certificado reais nunca entram neles.
     */
    'emissor' => env('FISCAL_EMISSOR', 'notaas'),

    'notaas' => [
        // SEGREDO: só no .env, nunca commitado.
        'api_key' => env('NOTAAS_API_KEY'),
        'base_url' => env('NOTAAS_BASE_URL', 'https://platform.notaas.com.br/api/v1'),
        // Segredo do webhook (HMAC-SHA256 do corpo, header X-Notaas-Signature).
        // Obrigatório: vazio, o webhook recusa todo evento (desde 08/12/2026).
        'webhook_secret' => env('NOTAAS_WEBHOOK_SECRET'),
        // Notas por mês do plano contratado, para o contador do admin na
        // lista. O gratuito é de 20 (29/11/2026), e todas as origens somam.
        // Zero mostra só a contagem, sem limite.
        'limite_mensal' => (int) env('NOTAAS_LIMITE_MENSAL', 20),
    ],

    /*
     * Emissão direta pelo Portal Nacional (Sefin Nacional), sem a Notaas.
     * Ver docs/superpowers/specs/2026-12-09-emissao-direta-portal-nacional.md.
     *
     * O certificado A1 da HelpFlux assina o XML e autentica a conexão (TLS
     * mútuo). O arquivo fica FORA do repositório, legível só pelo usuário do
     * app, e a senha só no .env: os dois são segredo.
     */
    'nacional' => [
        // 'producao' ou 'producao_restrita' (homologação, sem validade
        // jurídica). A produção restrita só é usada pelo nacional:testar.
        'ambiente' => env('NACIONAL_AMBIENTE', 'producao'),
        'certificado' => env('NACIONAL_CERTIFICADO'),
        'certificado_senha' => env('NACIONAL_CERTIFICADO_SENHA'),
        // Opcional: arquivo PEM com a cadeia do certificado do SERVIDOR da
        // Sefin, para o caso de ela não fechar com as autoridades do sistema.
        'cadeia_do_servidor' => env('NACIONAL_CADEIA_DO_SERVIDOR'),
        // A série da DPS da HelpFlux. Faixa de aplicativo próprio: 00001 a
        // 49999 (a Notaas usa a 01608, o emissor web a 70000). Desde a fase 2
        // do multiempresa (10/12/2026) a série é de cada empresa
        // (`empresas.serie_dps`): este valor só criou a da HelpFlux na
        // migração e serve aos comandos sem banco. Trocar aqui não muda a
        // série das notas.
        'serie' => env('NACIONAL_SERIE', '00001'),
        // Endereços do leiaute 1.02 (NT 009), conferidos na página oficial
        // e no OpenAPI da v2 em 09/12/2026. Na produção o 1.02 fica em /v2 (o
        // /SefinNacional é o 1.01, com fim por anunciar); a produção restrita
        // tem um endereço só, que desde 07/12/2026 aceita só o 1.02. O
        // DANFSe não sai de lá: a API dele no ADN está suspensa desde a
        // NT 008 (03/08/2026), e ele é gerado aqui (Nacional\Danfse).
        'enderecos' => [
            'producao' => [
                'sefin' => 'https://sefin.nfse.gov.br/v2',
                // O 1.01, para a reserva do E0657 (abaixo). Era o endereço do
                // nosso primeiro desenho, conferido na página oficial em
                // 09/12/2026; a Notaas emitiu por ele até essa data.
                'sefin_101' => 'https://sefin.nfse.gov.br/SefinNacional',
                // A parametrização dos municípios no ADN (convênio e
                // serviços), que o cadastro de empresa e de perfil confere
                // (ParametrizacaoMunicipal). Lida com o certificado da
                // HelpFlux em 10 e 11/12/2026, também para outros municípios.
                'parametrizacao' => 'https://adn.nfse.gov.br/parametrizacao',
            ],
            'producao_restrita' => [
                'sefin' => 'https://sefin.producaorestrita.nfse.gov.br/API/SefinNacional',
                'parametrizacao' => 'https://adn.producaorestrita.nfse.gov.br/parametrizacao',
            ],
        ],
        /*
         * A reserva do E0657 (10/12/2026). Santa Maria de Jetibá parametrizou
         * retenção do ISS pelo tomador em todos os serviços para tomador com
         * CNPJ, e o contador orienta "não retido". No 1.01 a parametrização é
         * um alerta (dezenas de notas para CNPJ aceitas desde 01/08/2026); no
         * 1.02 ela recusa (E0657), e o 1.02 não tem campo para justificar.
         * Ligada, a nota que o 1.02 recusar com E0657 vai de novo no 1.01, com
         * outra DPS. Desligue quando a prefeitura corrigir a regra ou quando
         * o 1.01 sair do ar.
         */
        'reserva_no_e0657' => (bool) env('NACIONAL_RESERVA_E0657', true),
        // A faixa do admin avisa quando o certificado está para vencer, e o
        // e-mail sai a partir daí (AvisarCertificadoCommand).
        'dias_de_aviso_do_certificado' => 30,
        // A linha de comando que lê o .pfx em formato antigo (PfxLegado).
        'openssl' => env('NACIONAL_OPENSSL', 'openssl'),
    ],

    /*
     * O emitente: HELPFLUX SOLUCOES EM TECNOLOGIA LTDA.
     *
     * Desde a fase 1 do multiempresa (10/12/2026) o emitente é a empresa da
     * nota (tabela `empresas`), e a HelpFlux é a nº 1. Estes valores só
     * servem para a migração criar a empresa nº 1: nada em app/ lê daqui
     * (EmpresaTest confere). Mudar o emitente é mudar a linha da empresa.
     *
     * CNPJ e município saem impressos em toda nota, não são segredo. A
     * inscrição municipal do prestador não vai em lugar nenhum: mandá-la no
     * corpo da emissão faz a Notaas recusar com E0120, e a DPS não precisa
     * dela.
     */
    'prestador' => [
        'razao_social' => 'HELPFLUX SOLUCOES EM TECNOLOGIA LTDA',
        'cnpj' => env('FISCAL_CNPJ', '58063432000121'),
        'codigo_municipio' => env('FISCAL_IBGE', '3204559'), // Santa Maria de Jetibá-ES
        'nome_municipio' => env('FISCAL_MUNICIPIO', 'Santa Maria de Jetibá'),
        /*
         * A situação no Simples Nacional, que vai na DPS do Portal Nacional
         * (`prest/regTrib`) e precisa bater com o cadastro do Simples na data
         * da competência (E0160): ME/EPP (3), apurando os tributos pelo
         * Simples (1), sem regime especial (0). É a da NFS-e real nº 32.
         */
        'simples_nacional' => [
            'op_simp_nac' => 3,
            'reg_ap_trib_sn' => 1,
            'reg_esp_trib' => 0,
        ],
    ],

    /*
     * De onde a nota pode nascer: o valor gravado em `notas.origem`, com o
     * rótulo que a tela mostra.
     *
     * A lista mora aqui, e não repetida em cada tela e filtro, porque cada
     * SaaS novo entra em todos esses lugares de uma vez: antes dela, a origem
     * estava escrita à mão no filtro da lista e no selo da tela, e um SaaS
     * novo ficaria fora do filtro sem ninguém notar. `manual` é a emissão
     * pela tela; as demais chegam pela API, cada uma com a sua aplicação
     * (tabela `aplicacoes`).
     */
    'origens' => [
        'manual' => 'Manual',
        'treinaedu' => 'TreinaEdu',
        'helpdiet' => 'HelpDiet',
        'hotelemdia' => 'Hotel em Dia',
        'helpcheck' => 'HelpCheck',
        'nutriii' => 'Nutriii',
    ],

    /*
     * Os perfis de serviço moravam aqui até 10/12/2026. Desde a fase 2 do
     * multiempresa são de cada empresa, na tabela `perfis` (App\Models\Perfil),
     * e os três da HelpFlux foram para lá com os mesmos valores; a procedência
     * de cada um ficou na coluna `procedencia`.
     */
];
