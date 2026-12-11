<?php

namespace App\Providers;

use App\Models\Nota;
use App\Models\User;
use App\Services\Emissor\Emissor;
use App\Services\Emissor\EmissorFalso;
use App\Services\Emissor\NacionalEmissor;
use App\Services\Emissor\NotaasEmissor;
use App\Support\EmpresaAtual;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Uma por requisição ou job: a empresa de quem usa o sistema agora.
        $this->app->scoped(EmpresaAtual::class);

        // O emissor das notas novas, pelo FISCAL_EMISSOR. O falso é ligado em
        // teste e no E2E. Nota que já existe fala com o gateway que gravou,
        // pelo Emissores, que no modo falso resolve este binding (os testes o
        // trocam por aqui).
        $this->app->bind(Emissor::class, fn () => match (config('fiscal.emissor')) {
            'fake' => new EmissorFalso,
            'nacional' => new NacionalEmissor,
            default => new NotaasEmissor,
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // O que só o admin faz, como a troca do certificado A1.
        Gate::define('admin', fn (User $usuario) => $usuario->ehAdmin());
        // O cadastro de empresas e perfis (as telas da plataforma).
        Gate::define('plataforma', fn (User $usuario) => $usuario->ehDaPlataforma());
        // Cancelar, verificar e repetir: o mesmo recorte da lista.
        Gate::define('gerir-nota', fn (User $usuario, Nota $nota) => $nota->estaVisivelPara($usuario));

        // Senha de 12 caracteres para cima (11/12/2026), e em produção também
        // fora das que já vazaram: o Laravel manda ao Have I Been Pwned só
        // os cinco primeiros caracteres do hash SHA-1, nunca a senha. Fora da
        // produção não há essa consulta, para nenhum teste depender da rede.
        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(12)->uncompromised()
            : Password::min(12));

        // Limite da API dos SaaS, por APLICAÇÃO e não por IP: os SaaS rodam
        // na mesma VPS e sairiam pelo mesmo endereço. 120 por minuto folga
        // para a cobrança mensal de um SaaS sair num lote só, e ainda segura
        // um cliente em laço antes que ele vire uma fila de notas na Notaas.
        RateLimiter::for('api', function (Request $request) {
            $aplicacao = $request->attributes->get('aplicacao');

            return Limit::perMinute(120)
                ->by($aplicacao ? 'aplicacao:'.$aplicacao->id : 'ip:'.$request->ip());
        });
    }
}
