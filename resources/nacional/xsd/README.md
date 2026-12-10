# Esquemas XSD da NFS-e Nacional

Cópia dos esquemas oficiais, usada nos testes (`tests/Feature/Nacional`) e
no `php artisan nacional:testar` para validar a DPS e o pedido de
cancelamento antes de qualquer envio. A emissão em si não valida por eles:
a Sefin valida pelo mesmo esquema e responde com o erro
(`App\Services\Emissor\Nacional\EsquemaNacional`). Cada leiaute tem a sua
pasta: a de `DpsNacional::VERSAO` e a de `DpsNacional::RESERVA`.

- **1.02** (NT 009): `esquemas-xsd-v1.02-20261208.zip`, baixado em 09/12/2026
  de https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual.
  Cópia sem mudança nenhuma.
- **1.01**: `esquemas-xsd-v1.01-20260209.zip`, baixado em 09/12/2026 do mesmo
  lugar. Saiu em 09/12/2026 e voltou em 10/12/2026 como reserva do E0657 (a
  regra de retenção de Santa Maria de Jetibá recusa no 1.02 e só alerta no
  1.01; ver o CLAUDE.md). Duas mudanças na cópia, e só estas:
  1. `xmldsig-core-schema.xsd`: sem o `<!DOCTYPE>`, que aponta para um DTD na
     internet. A validação não pode depender de rede.
  2. `tiposSimples_v1.01.xsd`, tipo `TSSerieDPS`: o padrão oficial é
     `^0{0,4}\d{1,5}$`. Em XSD, `^` e `$` não são âncoras, são caracteres, e
     o libxml recusa qualquer série, inclusive a da NFS-e real nº 32. Na cópia
     o padrão é `0{0,4}\d{1,5}`, que quer dizer o mesmo (todo padrão de XSD já
     vale para o valor inteiro). O 1.02 corrigiu o padrão do mesmo jeito.

Se uma versão nova trouxer algum desses problemas de volta, remende só o
necessário e explique aqui. Quando o 1.01 sair de vez (ou a prefeitura
corrigir a regra), apague a pasta dele junto com a reserva.

Ao trocar de versão, baixe o zip novo, mude `DpsNacional::VERSAO`, rode
`tests/Feature/Nacional` e `nacional:testar --so-validar`, depois a volta
completa na produção restrita. O XML de nota real não entra no repositório:
traz os dados do tomador.
