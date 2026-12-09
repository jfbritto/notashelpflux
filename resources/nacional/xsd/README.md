# Esquemas XSD da NFS-e Nacional

Cópia dos esquemas oficiais, usada nos testes (`tests/Feature/Nacional`) e
no `php artisan nacional:testar` para validar a DPS e o pedido de
cancelamento antes de qualquer envio. A emissão em si não valida por eles:
a Sefin valida pelo mesmo esquema e responde com o erro
(`App\Services\Emissor\Nacional\EsquemaNacional`). A pasta usada é a de
`DpsNacional::VERSAO`.

- **1.02** (NT 009): `esquemas-xsd-v1.02-20261208.zip`, baixado em 09/12/2026
  de https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual

Cópia sem mudança nenhuma. O 1.01 precisava de dois remendos (o `<!DOCTYPE>`
do xmldsig apontando para um DTD na internet e o padrão `^0{0,4}\d{1,5}$` da
série, que o libxml lê com `^` e `$` literais), e o 1.02 já veio sem os dois
problemas. Se uma versão nova trouxer algo assim de volta, remende só o
necessário e explique aqui.

Ao trocar de versão, baixe o zip novo, mude `DpsNacional::VERSAO`, rode
`tests/Feature/Nacional` e `nacional:testar --so-validar`, depois a volta
completa na produção restrita. O XML de nota real não entra no repositório:
traz os dados do tomador.
