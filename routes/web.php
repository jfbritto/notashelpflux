<?php

use App\Http\Controllers\CertificadoController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\ConsultaController;
use App\Http\Controllers\DocumentoController;
use App\Http\Controllers\NotaasWebhookController;
use App\Http\Controllers\NotaController;
use App\Http\Controllers\PainelController;
use App\Http\Controllers\Plataforma\EmpresaController;
use App\Http\Controllers\Plataforma\MasterDaEmpresaController;
use App\Http\Controllers\Plataforma\PerfilController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\UsuarioController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// A plataforma tem um trabalho só: emitir nota. Não há página de apresentação
// nem painel; quem entra vai direto para onde trabalha.
Route::get('/', fn () => redirect()->route(auth()->check() ? 'painel' : 'login'));

// O destino do login (Breeze manda para 'dashboard'): o painel.
Route::get('/dashboard', fn () => redirect()->route('painel'))
    ->middleware(['auth'])
    ->name('dashboard');

// Retorno da Notaas. Fora do CSRF porque é chamada de servidor para servidor,
// e protegido pela assinatura HMAC conferida no controller.
//
// Exclui a classe-mãe. No Laravel 13 o grupo `web` aplica PreventRequestForgery,
// e VerifyCsrfToken e ValidateCsrfToken são filhas dela. O Router só tira o
// middleware que é a classe excluída ou uma filha dela, então excluir
// VerifyCsrfToken (como estava até 13/10/2026) deixava o CSRF ligado. A Notaas
// recebia 419 e as notas só fechavam pela reconciliação.
//
// O teste de assinatura inválida não pegava isso: nos testes o Laravel desliga
// o CSRF sozinho. Quem pega é RotaDoWebhookSemCsrfTest, que confere a pilha de
// middleware da rota.
Route::post('/webhooks/notaas', [NotaasWebhookController::class, 'handle'])
    ->name('webhooks.notaas')
    ->withoutMiddleware(PreventRequestForgery::class);

// XML e DANFSe das notas do Portal Nacional, que ficam guardados aqui. Sem
// login e com link assinado sem validade: os SaaS mandam o link por e-mail ao
// cliente (DocumentosDaNota).
Route::get('/documentos/{nota}/{tipo}', DocumentoController::class)
    ->middleware('signed')
    ->whereIn('tipo', ['pdf', 'xml'])
    ->name('notas.documento');

Route::middleware('auth')->group(function () {
    Route::get('/painel', PainelController::class)->name('painel');
    Route::get('/notas', [NotaController::class, 'index'])->name('notas.index');
    Route::get('/notas/nova', [NotaController::class, 'create'])->name('notas.create');
    Route::post('/notas', [NotaController::class, 'store'])->name('notas.store');
    Route::post('/notas/{nota}/cancelar', [NotaController::class, 'cancelar'])->name('notas.cancelar');
    Route::post('/notas/{nota}/verificar', [NotaController::class, 'verificar'])->name('notas.verificar');
    // A nota de um sistema recusada pela prefeitura: só o master emite de novo.
    Route::post('/notas/{nota}/emitir-de-novo', [NotaController::class, 'emitirDeNovo'])
        ->middleware('can:admin')->name('notas.emitir-de-novo');

    // Conveniência do formulário. Autenticadas para não virarem proxy aberto
    // de consulta a serviço de terceiro em nome do nosso IP.
    Route::get('/consultas/cep/{cep}', [ConsultaController::class, 'cep'])->name('consultas.cep');
    Route::get('/consultas/cnpj/{cnpj}', [ConsultaController::class, 'cnpj'])->name('consultas.cnpj');
    // Os clientes já atendidos (ClientesDasNotas). POST, mesmo só lendo: a
    // busca leva nome e CPF, e o endereço de um GET fica no log do nginx.
    Route::post('/consultas/clientes', ClienteController::class)->name('consultas.clientes');

    // O certificado A1 do Portal Nacional: só o admin, e com a senha do
    // login confirmada (password.confirm, vale 3 h), porque é a chave que
    // assina as notas e a conexão com a Sefin.
    Route::middleware(['can:admin', 'password.confirm'])->group(function () {
        Route::get('/certificado', [CertificadoController::class, 'index'])->name('certificado.index');
        Route::post('/certificado', [CertificadoController::class, 'store'])->name('certificado.store');
        Route::post('/certificado/conferir', [CertificadoController::class, 'conferir'])->name('certificado.conferir');

        Route::get('/usuarios', [UsuarioController::class, 'index'])->name('usuarios.index');
        Route::get('/usuarios/novo', [UsuarioController::class, 'create'])->name('usuarios.create');
        Route::post('/usuarios', [UsuarioController::class, 'store'])->name('usuarios.store');
        Route::get('/usuarios/{usuario}/editar', [UsuarioController::class, 'edit'])->name('usuarios.edit');
        Route::put('/usuarios/{usuario}', [UsuarioController::class, 'update'])->name('usuarios.update');
        Route::post('/usuarios/{usuario}/desativar', [UsuarioController::class, 'desativar'])->name('usuarios.desativar');
        Route::post('/usuarios/{usuario}/reativar', [UsuarioController::class, 'reativar'])->name('usuarios.reativar');
        Route::post('/usuarios/{usuario}/zerar-dois-fatores', [UsuarioController::class, 'zerarDoisFatores'])->name('usuarios.zerar-dois-fatores');
    });

    // A aba Empresas, da plataforma (multiempresa, decisão 7): o cadastro
    // das empresas clientes, dos perfis e do primeiro master. Também com a
    // senha confirmada: daqui se cria master em qualquer empresa. A
    // plataforma não vê as notas dos clientes.
    Route::middleware(['can:plataforma', 'password.confirm'])->prefix('plataforma')->name('plataforma.')
        ->whereNumber(['empresa', 'perfil'])->group(function () {
            Route::get('/empresas', [EmpresaController::class, 'index'])->name('empresas.index');
            Route::get('/empresas/nova', [EmpresaController::class, 'create'])->name('empresas.create');
            Route::post('/empresas', [EmpresaController::class, 'store'])->name('empresas.store');
            Route::get('/empresas/{empresa}', [EmpresaController::class, 'show'])->name('empresas.show');
            Route::get('/empresas/{empresa}/editar', [EmpresaController::class, 'edit'])->name('empresas.edit');
            Route::put('/empresas/{empresa}', [EmpresaController::class, 'update'])->name('empresas.update');
            Route::post('/empresas/{empresa}/convenio', [EmpresaController::class, 'conferirConvenio'])->name('empresas.convenio');

            Route::get('/empresas/{empresa}/perfis/novo', [PerfilController::class, 'create'])->name('perfis.create');
            Route::post('/empresas/{empresa}/perfis', [PerfilController::class, 'store'])->name('perfis.store');
            Route::get('/empresas/{empresa}/perfis/{perfil}/editar', [PerfilController::class, 'edit'])->name('perfis.edit');
            Route::put('/empresas/{empresa}/perfis/{perfil}', [PerfilController::class, 'update'])->name('perfis.update');

            Route::get('/empresas/{empresa}/masters/novo', [MasterDaEmpresaController::class, 'create'])->name('masters.create');
            Route::post('/empresas/{empresa}/masters', [MasterDaEmpresaController::class, 'store'])->name('masters.store');
        });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

require __DIR__.'/auth.php';
