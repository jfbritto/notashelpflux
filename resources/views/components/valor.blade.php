@props(['centavos', 'texto' => null])

{{-- Um valor em reais que o olhinho esconde (app.css, .valor-empilhado): o
     valor e a máscara ocupam a mesma célula e trocam por visibility, então
     nada muda de largura. `texto` troca o formato (o rótulo do eixo). O
     arquivo termina sem quebra de linha, senão ela vira um espaço antes do
     que vem depois ("(R$ 5.196,50 )"). --}}
<span {{ $attributes->merge(['class' => 'valor-empilhado whitespace-nowrap']) }}><span class="valor-real">{{ $texto ?? 'R$ '.number_format($centavos / 100, 2, ',', '.') }}</span><span class="valor-mascara tracking-widest text-gray-400">R$ ••••</span></span>