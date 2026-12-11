{{-- O QR code e a chave para digitar, nas duas telas que ligam o aplicativo
     (o primeiro login e a troca de aparelho). O SVG é desenhado no servidor
     (DoisFatores::qrCode): o endereço leva o segredo e não sai daqui. --}}
<ol class="space-y-5 text-sm text-gray-600">
    <li>
        <p><span class="font-semibold text-gray-800">1.</span> Instale um aplicativo autenticador no celular, se ainda não tiver: Google Authenticator, Microsoft Authenticator ou o do seu gerenciador de senhas (1Password, Bitwarden).</p>
    </li>
    <li>
        <p><span class="font-semibold text-gray-800">2.</span> No aplicativo, adicione uma conta lendo este QR code:</p>
        <div class="mt-3 flex justify-center">
            <div class="h-48 w-48 rounded-lg bg-white p-2 ring-1 ring-gray-200 [&>svg]:h-full [&>svg]:w-full" data-qr-code>{!! $qrCode !!}</div>
        </div>
        <p class="mt-3 text-xs text-gray-500">Não consegue ler? Escolha digitar a chave e use esta:</p>
        <p class="mt-1 select-all break-all rounded-lg bg-gray-50 px-3 py-2 font-mono text-sm tracking-wider text-gray-800 ring-1 ring-gray-200" data-segredo>{{ $segredo }}</p>
    </li>
    <li>
        <p><span class="font-semibold text-gray-800">3.</span> Digite o código de seis dígitos que o aplicativo mostrar.</p>
    </li>
</ol>
