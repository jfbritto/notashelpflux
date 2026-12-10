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
            ],
            'producao_restrita' => [
                'sefin' => 'https://sefin.producaorestrita.nfse.gov.br/API/SefinNacional',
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
     * Perfis de serviço.
     *
     * Os códigos de nutrição foram conferidos contra uma DANFSe real de
     * 06/08/2026; os de software são os que o TreinaEdu emite há meses.
     *
     * `local_prestacao_padrao` diz só o que a TELA SUGERE. A nota grava o
     * município escolhido, porque local da prestação e município de incidência
     * do ISS são campos diferentes e divergem: naquela nota o atendimento foi
     * em Vitória e o ISS ficou em Santa Maria de Jetibá.
     */
    'perfis' => [
        /*
         * Assinatura de SaaS. Sai sozinha, a cada cobrança paga, pela API.
         * `manual => false` tira do formulário: o que é automático não deve
         * estar à mão para alguém emitir em duplicidade sem perceber.
         *
         * Confirmado contra nota real (RPS 189, 04/08/2026, mensalidade do
         * HelpDiet para a Natal Ponta Negra Hotel LTDA).
         */
        'software' => [
            'rotulo' => 'Licenciamento de software',
            'item_lista_servico' => '1.05',
            'codigo_tributacao_nacional' => '010501',
            'nbs' => '1.1103.22.00',
            'descricao_padrao' => 'Licenciamento de uso de software',
            'local_prestacao_padrao' => 'prestador',
            'aliquota' => 2.01,
            'manual' => false,

            /*
             * Reforma tributária (IBS/CBS, LC 214/2025). Valores copiados de
             * uma NFS-e real emitida no Emissor Nacional para este mesmo
             * serviço (cTribNac 01.05.01, NBS 1.1103.22.00): CST 000
             * (tributação integral), cClassTrib 000001, cIndOp 100501.
             *
             * Os três perfis têm o grupo, cada um copiado de uma nota real do
             * seu serviço: a combinação NBS + indicador + classificação muda
             * de serviço para serviço, e a Notaas exige que ela forme uma
             * tupla válida do Anexo VIII (recusa com 400 quando há mais de um
             * enquadramento e ninguém escolheu). Perfil novo só ganha o grupo
             * depois de conferido contra nota real: mandar um palpite é pior
             * do que deixar a Notaas resolver; e o Simples Nacional está
             * dispensado de destacar IBS/CBS em 2026. O NBS que vai no grupo é o do próprio perfil,
             * acima: os dois não podem divergir.
             */
            'ibscbs' => [
                'cst' => '000',
                'classificacao_tributaria' => '000001',
                'indicador_operacao' => '100501',
            ],
            // O cIndOp 100501 põe o IBS no endereço do tomador, e o Portal
            // Nacional recusa a DPS sem ele inteiro (E0239, regra 282;
            // produção restrita, 09/12/2026). EmitirNota completa pela
            // Receita (EnderecoDoTomador). A Notaas não exige.
            'exige_endereco_do_tomador' => true,
        ],

        /*
         * Desenvolvimento sob medida, cobrado por projeto.
         *
         * Confirmado contra nota real (RPS 181, 06/07/2026, para a IJR Media
         * Holdings LLC, cliente de desenvolvimento recorrente): 1.01 é
         * mesmo "análise e desenvolvimento de sistemas". Antes deste
         * documento aparecer, este item estava marcado como pendente de
         * confirmação com a contabilidade; a nota real resolve a dúvida.
         *
         * Descrição e IBS/CBS copiados da NFS-e nº 25 emitida no portal
         * nacional em 23/09/2026 (ALL IN CRED, 01.01.01, NBS 1.1502.20.00):
         * a primeira nota de desenvolvimento pela plataforma (nº 41,
         * 21/10/2026) saiu sem o grupo IBS/CBS e com "Finalidade" em branco,
         * diferente da do portal. Mesma tupla do software (CST 000,
         * cClassTrib 000001, cIndOp 100501), agora conferida contra nota real
         * deste serviço.
         */
        'desenvolvimento' => [
            'rotulo' => 'Desenvolvimento de sistemas',
            'item_lista_servico' => '1.01',
            'codigo_tributacao_nacional' => '010101',
            'nbs' => '1.1502.20.00',
            'descricao_padrao' => 'Análise e desenvolvimento de sistemas.',
            'local_prestacao_padrao' => 'prestador',
            'aliquota' => 2.01,
            'manual' => true,
            'ibscbs' => [
                'cst' => '000',
                'classificacao_tributaria' => '000001',
                'indicador_operacao' => '100501',
            ],
            // O cIndOp 100501 põe o IBS no endereço do tomador, e o Portal
            // Nacional recusa a DPS sem ele inteiro (E0239, regra 282;
            // produção restrita, 09/12/2026). EmitirNota completa pela
            // Receita (EnderecoDoTomador). A Notaas não exige.
            'exige_endereco_do_tomador' => true,
        ],

        /*
         * Atendimento nutricional. Códigos conferidos contra a DANFSe de
         * 06/08/2026.
         *
         * IBS/CBS copiado da NFS-e nº 26 emitida no portal nacional em
         * 05/10/2026 (04.10.01, NBS 1.2301.99.00). NÃO é a tupla do software:
         * CST 200 (alíquota reduzida), cClassTrib 200029 (redução de 60%) e
         * cIndOp 030101. Com ele o IBS incide em Santa Maria de Jetibá mesmo
         * quando o local da prestação é outro: a nº 42 (21/10/2026), a
         * primeira pela plataforma, saiu com atendimento em São Paulo e
         * incidência em Santa Maria, como a nº 26. O local da prestação não
         * muda onde o IBS (nem o ISS) é devido.
         */
        'nutricao' => [
            'rotulo' => 'Atendimento nutricional',
            'item_lista_servico' => '4.10',
            'codigo_tributacao_nacional' => '041001',
            'nbs' => '1.2301.99.00',
            'descricao_padrao' => 'Atendimentos nutricionais',
            'local_prestacao_padrao' => 'tomador',
            'aliquota' => 2.01,
            'manual' => true,
            'ibscbs' => [
                'cst' => '200',
                'classificacao_tributaria' => '200029',
                'indicador_operacao' => '030101',
            ],
        ],
    ],
];
