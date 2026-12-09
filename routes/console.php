<?php

use Illuminate\Support\Facades\Schedule;

// A reconciliação fecha o que o webhook não fechou: consulta o emissor e
// aplica o desfecho. Até 13/10/2026 era ela que fechava tudo, porque o webhook
// da Notaas apontava só para o TreinaEdu (e o daqui respondia 419 até o PR
// #6). A cada 5 minutos com janela de 2, porque quem emite fica esperando o
// PDF; é barato, a consulta só acontece quando há nota em processando com id
// do emissor.
//
// Com o webhook daqui confirmado em produção e o endpoint antigo do TreinaEdu
// apagado na Notaas, isto pode relaxar para hourly com a janela padrão de 30
// minutos.
//
// Uma rodada por vez: com a Notaas fora do ar, cada consulta ou reenvio
// espera 30 s, e dez notas já passam dos 5 minutos. Sem a trava, a rodada
// seguinte reenviaria as mesmas notas junto com a anterior. Trava de 10 min,
// e não as 24 h padrão, para um processo morto não parar a reconciliação.
Schedule::command('notas:reconciliar --minutos=2')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// O retorno aos SaaS (EnviarRetorno) é um job com três tentativas e espera
// crescente. As tentativas só existem numa fila de verdade: com
// QUEUE_CONNECTION=sync o envio acontece uma vez, na hora, e a falha fica só
// no log. Não há supervisor na VPS, então quem esvazia a fila `database` é o
// próprio agendador, a cada minuto. Com a fila `sync` este comando não acha
// nada e sai na hora.
Schedule::command('queue:work --stop-when-empty --max-time=50')
    ->everyMinute()
    // Trava de 5 min, não as 24 h padrão: se um processo morrer no meio, a
    // fila volta a andar em minutos, e não no dia seguinte.
    ->withoutOverlapping(5);

// O certificado A1 vale um ano e vence sem barulho: o e-mail aos admins sai
// nos dias de AvisarCertificadoCommand. Às 8h de Brasília, fora da janela das
// atualizações do servidor e das tarefas da madrugada (02:10 às 05:00).
Schedule::command('nacional:avisar-certificado')
    ->dailyAt('08:00')
    ->timezone('America/Sao_Paulo');
