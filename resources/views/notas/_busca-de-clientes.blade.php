{{-- O cliente já atendido (15/12/2026): tirado das notas manuais emitidas
     (ClientesDasNotas). Escolher preenche só o cliente; o resto da última nota
     vem pelo "Copiar também". O campo não tem `name`: não vai no formulário.
     Mora dentro do formularioDaNota, que recebe o cliente pelo evento. --}}
<div class="mb-5" data-busca-de-clientes>
    <div x-data="buscaDeClientes" class="relative" @click.outside="aberta = false" @keydown.escape="aberta = false">
        <label for="busca_de_cliente" class="mb-1.5 block text-sm font-medium text-gray-700">Cliente já atendido</label>
        <input id="busca_de_cliente" type="text" role="combobox" autocomplete="off"
               aria-autocomplete="list" aria-controls="clientes_ja_atendidos"
               :aria-expanded="aberta ? 'true' : 'false'" :aria-activedescendant="aberta && clientes[ativo] ? 'cliente_' + ativo : null"
               class="w-full rounded-lg border border-emerald-200 bg-emerald-50/50 px-3 py-2.5 text-sm focus:border-emerald-500 focus:ring-emerald-500"
               placeholder="Busque por nome, CNPJ ou CPF"
               x-model="busca" @focus="procurar()" @click="aberta = true" @input.debounce.250ms="procurar()"
               @keydown.down.prevent="mover(1)" @keydown.up.prevent="mover(-1)"
               @keydown.enter.prevent="escolher(clientes[ativo])" @keydown.tab="aberta = false">

        <ul id="clientes_ja_atendidos" role="listbox" aria-label="Clientes já atendidos"
            x-show="aberta && clientes.length" x-cloak
            class="absolute z-20 mt-1 max-h-80 w-full overflow-auto rounded-lg border border-gray-200 bg-white py-1 shadow-lg">
            <template x-for="(c, i) in clientes" :key="c.documento">
                <li role="option" :id="'cliente_' + i" :aria-selected="i === ativo ? 'true' : 'false'"
                    @click="escolher(c)" @mouseenter="ativo = i"
                    :class="i === ativo ? 'bg-emerald-50' : ''" class="cursor-pointer px-3 py-2">
                    <span class="block text-sm font-medium text-gray-800" x-text="c.nome"></span>
                    <span class="block text-xs text-gray-500">
                        <span class="tabular-nums" x-text="c.documentoFormatado"></span> ·
                        <span x-text="c.servico"></span>, nota <span x-text="c.nota"></span>
                    </span>
                </li>
            </template>
        </ul>
        <p class="mt-1 text-xs text-gray-500" x-show="aviso" x-cloak x-text="aviso" role="status"></p>
    </div>

    <p x-show="escolhido && escolhido.documento === documentoLimpo" x-cloak class="mt-2 text-xs text-emerald-700" data-cliente-escolhido>
        Preenchemos com os dados da nota <span x-text="escolhido?.nota"></span>. Confira antes de emitir.
        <a :href="escolhido?.copiar" class="font-semibold underline hover:text-emerald-900">Copiar também o serviço, a descrição e o valor</a>
    </p>
</div>

@push('scripts')
<script>
    document.addEventListener('alpine:init', () => {
        Alpine.data('buscaDeClientes', () => ({
            busca: '',
            clientes: [],
            ativo: 0,
            aberta: false,
            aviso: '',
            // A resposta que demorou não passa por cima da busca mais nova.
            pedido: 0,

            async procurar() {
                const pedido = ++this.pedido;
                this.aviso = '';

                try {
                    const r = await fetch(@js(route('consultas.clientes')), {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        },
                        body: JSON.stringify({ busca: this.busca }),
                    });
                    if (!r.ok) throw new Error(r.status);
                    const clientes = await r.json();
                    if (pedido !== this.pedido) return;

                    this.clientes = clientes;
                    this.ativo = 0;
                    this.aberta = true;
                    if (!clientes.length) this.aviso = 'Nenhum cliente com esse nome ou documento. Preencha os dados abaixo.';
                } catch (e) {
                    if (pedido !== this.pedido) return;
                    this.clientes = [];
                    this.aviso = 'A busca não respondeu. Preencha os dados abaixo.';
                }
            },

            mover(passo) {
                if (!this.clientes.length) return;
                this.aberta = true;
                this.ativo = (this.ativo + passo + this.clientes.length) % this.clientes.length;
                this.$nextTick(() => document.getElementById('cliente_' + this.ativo)?.scrollIntoView({ block: 'nearest' }));
            },

            // O Enter com a lista fechada não escolhe ninguém, nem envia a nota.
            escolher(cliente) {
                if (!cliente || !this.aberta) return;
                this.pedido++;
                this.aberta = false;
                this.busca = '';
                this.$dispatch('cliente-escolhido', cliente);
            },
        }));
    });
</script>
@endpush
