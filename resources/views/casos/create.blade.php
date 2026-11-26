<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Seguir un caso</h2>
    </x-slot>

    <script>
        /*
         * Juzgado actual del caso (Plan 2c, Task 9): con el radicado de 23 dígitos se preselecciona
         * el juzgado de radicación (sus 12 primeros dígitos) y se pregunta si el proceso sigue allí;
         * si no, listas en cascada como los filtros del portal. Opcional: sin respuesta, el caso
         * se registra igual (CPNU dirá el juzgado).
         */
        function registroJuzgado(config) {
            const vacio = { departamento: '', municipio: '', entidad: '', especialidad: '' };

            return {
                radicado: config.radicado || '',
                codigo: config.codigo || '',
                radicacion: null,        // despacho del juzgado de radicación (o null)
                buscado: '',             // 12 dígitos ya consultados
                sinRadicacion: false,    // el código de radicación no está en el catálogo
                respuesta: config.codigo ? 'otro' : '', // '' | 'si' | 'otro'
                sel: { ...vacio },
                listas: { departamentos: [], municipios: [], entidades: [], especialidades: [], despachos: [] },
                texto: '',
                buscando: false,
                error: '',

                init() {
                    this.alCambiarRadicado();
                    if (this.codigo) {
                        this.preparar(this.codigo, true);
                    }
                },

                digitos() {
                    return this.radicado.replace(/\D/g, '');
                },

                async pedir(url) {
                    const r = await fetch(url, { headers: { 'Accept': 'application/json' } });
                    if (r.status === 404) {
                        return null;
                    }
                    if (!r.ok) {
                        throw new Error('HTTP ' + r.status);
                    }

                    return r.json();
                },

                url(nivel, params) {
                    const u = new URL(config.urls[nivel], window.location.origin);
                    Object.entries(params || {}).forEach(([k, v]) => { if (v) u.searchParams.set(k, v); });

                    return u.toString();
                },

                async alCambiarRadicado() {
                    const d = this.digitos();
                    if (d.length !== 23) {
                        return;
                    }
                    const codigo = d.slice(0, 12);
                    if (codigo === this.buscado) {
                        return;
                    }
                    if (this.buscado && this.respuesta === 'si') {
                        // Otro radicado: la confirmación anterior ya no vale.
                        this.respuesta = '';
                        this.codigo = '';
                    }
                    this.buscado = codigo;
                    this.error = '';
                    try {
                        const r = await this.pedir(config.urls.codigo.replace('__CODIGO__', codigo));
                        this.radicacion = r ? r.despacho : null;
                        this.sinRadicacion = r === null;
                        if (this.radicacion && this.codigo === this.radicacion.codigo) {
                            this.respuesta = 'si'; // vuelve del formulario con errores
                        }
                        if (this.sinRadicacion && !this.respuesta) {
                            this.respuesta = 'otro';
                            await this.cargar('departamentos');
                        }
                    } catch (e) {
                        this.error = 'No se pudo consultar el catálogo de juzgados. Puede registrar el caso sin confirmar el juzgado.';
                    }
                },

                async responder(valor) {
                    this.respuesta = valor;
                    if (valor === 'si' && this.radicacion) {
                        this.codigo = this.radicacion.codigo;

                        return;
                    }
                    this.codigo = '';
                    // Se parte del departamento y municipio del juzgado de radicación.
                    await this.preparar(this.radicacion ? this.radicacion.codigo : null, false);
                },

                /** Carga las listas y, con un código, deja elegidos sus niveles (y el despacho si $conDespacho). */
                async preparar(codigo, conDespacho) {
                    try {
                        await this.cargar('departamentos');
                        if (!codigo) {
                            return;
                        }
                        const p = { departamento: codigo.slice(0, 2), municipio: codigo.slice(2, 5), entidad: codigo.slice(5, 7), especialidad: codigo.slice(7, 9) };
                        this.sel.departamento = p.departamento;
                        await this.cargar('municipios');
                        this.sel.municipio = p.municipio;
                        if (!conDespacho) {
                            await this.cargar('entidades');

                            return;
                        }
                        await this.cargar('entidades');
                        this.sel.entidad = p.entidad;
                        await this.cargar('especialidades');
                        this.sel.especialidad = p.especialidad;
                        await this.cargar('despachos');
                    } catch (e) {
                        this.error = 'No se pudo consultar el catálogo de juzgados. Puede registrar el caso sin confirmar el juzgado.';
                    }
                },

                async cargar(nivel) {
                    const params = {
                        departamentos: {},
                        municipios: { departamento: this.sel.departamento },
                        entidades: { departamento: this.sel.departamento, municipio: this.sel.municipio },
                        especialidades: { departamento: this.sel.departamento, municipio: this.sel.municipio, entidad: this.sel.entidad },
                        despachos: { ...this.sel },
                    }[nivel];
                    const r = await this.pedir(this.url(nivel, params));
                    this.listas[nivel] = r ? r.opciones : [];
                },

                /** Cambió un nivel: se limpian los de abajo y se carga el siguiente. */
                async elegir(nivel) {
                    const orden = ['departamento', 'municipio', 'entidad', 'especialidad'];
                    const listas = ['municipios', 'entidades', 'especialidades', 'despachos'];
                    const i = orden.indexOf(nivel);
                    orden.slice(i + 1).forEach(n => { this.sel[n] = ''; });
                    listas.slice(i).forEach(l => { this.listas[l] = []; });
                    this.codigo = '';
                    if (this.sel[nivel]) {
                        try {
                            await this.cargar(listas[i]);
                        } catch (e) {
                            this.error = 'No se pudo consultar el catálogo de juzgados. Puede registrar el caso sin confirmar el juzgado.';
                        }
                    }
                },

                /** Búsqueda por texto: filtra la lista cargada o, sin la cascada completa, busca en el catálogo. */
                async buscar() {
                    if (this.sel.especialidad || this.texto.trim().length < 3) {
                        return;
                    }
                    this.buscando = true;
                    try {
                        const r = await this.pedir(this.url('despachos', { ...this.sel, q: this.texto.trim() }));
                        this.listas.despachos = r ? r.opciones : [];
                    } catch (e) {
                        this.error = 'No se pudo consultar el catálogo de juzgados.';
                    } finally {
                        this.buscando = false;
                    }
                },

                normalizar(t) {
                    return t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
                },

                despachosVisibles() {
                    const palabras = this.normalizar(this.texto).split(/[^a-z0-9]+/).filter(Boolean);

                    return this.listas.despachos.filter(d => {
                        const n = this.normalizar(d.nombre);

                        return palabras.every(p => n.includes(p));
                    });
                },

                elegido() {
                    if (!this.codigo) {
                        return null;
                    }
                    if (this.radicacion && this.radicacion.codigo === this.codigo) {
                        return this.radicacion.nombre;
                    }
                    const d = this.listas.despachos.find(x => x.codigo === this.codigo);

                    return d ? d.nombre : this.codigo;
                },

                omitir() {
                    this.respuesta = '';
                    this.codigo = '';
                },
            };
        }
    </script>

    <div class="py-12">
        <div class="max-w-xl mx-auto sm:px-6 lg:px-8 bg-white shadow-sm sm:rounded-lg p-6">
            <form method="POST" action="{{ route('casos.store') }}"
                  x-data="registroJuzgado(@js([
                      'radicado' => old('radicado', ''),
                      'codigo' => old('cod_despacho_confirmado', ''),
                      'urls' => [
                          'codigo' => route('casos.juzgados.codigo', ['codigo' => '__CODIGO__']),
                          'departamentos' => route('casos.juzgados.departamentos'),
                          'municipios' => route('casos.juzgados.municipios'),
                          'entidades' => route('casos.juzgados.entidades'),
                          'especialidades' => route('casos.juzgados.especialidades'),
                          'despachos' => route('casos.juzgados.despachos'),
                      ],
                  ]))">
                @csrf
                <div>
                    <x-input-label for="radicado" value="Radicado (23 dígitos)" />
                    <x-text-input id="radicado" name="radicado" type="text" class="mt-1 block w-full" :value="old('radicado')" required autofocus
                                  x-model="radicado" x-on:input="alCambiarRadicado()" inputmode="numeric" autocomplete="off" />
                    <x-input-error :messages="$errors->get('radicado')" class="mt-2" />
                </div>

                <input type="hidden" name="cod_despacho_confirmado" x-bind:value="codigo" value="{{ old('cod_despacho_confirmado') }}">

                <div class="mt-4 rounded-md border border-gray-200 p-4" x-show="radicacion || sinRadicacion || respuesta" x-cloak>
                    <template x-if="radicacion">
                        <div>
                            <p class="text-sm text-gray-700">Juzgado de radicación: <strong x-text="radicacion.nombre"></strong></p>
                            <p class="mt-2 text-sm font-medium text-gray-800">¿El proceso sigue en este juzgado?</p>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <button type="button" class="px-3 py-1 rounded-md border text-sm"
                                        x-bind:class="respuesta === 'si' ? 'bg-indigo-600 text-white border-indigo-600' : 'border-gray-300'"
                                        x-on:click="responder('si')">Sí</button>
                                <button type="button" class="px-3 py-1 rounded-md border text-sm"
                                        x-bind:class="respuesta === 'otro' ? 'bg-indigo-600 text-white border-indigo-600' : 'border-gray-300'"
                                        x-on:click="responder('otro')">No, está en otro</button>
                                <button type="button" class="px-3 py-1 text-sm text-gray-500 underline" x-show="respuesta" x-on:click="omitir()">No sé</button>
                            </div>
                        </div>
                    </template>
                    <p class="text-sm text-gray-700" x-show="sinRadicacion">
                        El juzgado de radicación no está en nuestro catálogo. Si sabe en qué juzgado está el proceso, elíjalo abajo.
                    </p>

                    <div class="mt-4 space-y-3" x-show="respuesta === 'otro'">
                        <div>
                            <x-input-label for="j-departamento" value="Departamento" />
                            <select id="j-departamento" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" x-model="sel.departamento" x-on:change="elegir('departamento')">
                                <option value="">Elija…</option>
                                <template x-for="o in listas.departamentos" :key="o.codigo">
                                    <option :value="o.codigo" x-text="o.nombre" :selected="o.codigo === sel.departamento"></option>
                                </template>
                            </select>
                        </div>
                        <div>
                            <x-input-label for="j-municipio" value="Municipio" />
                            <select id="j-municipio" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" x-model="sel.municipio" x-on:change="elegir('municipio')" x-bind:disabled="!sel.departamento">
                                <option value="">Elija…</option>
                                <template x-for="o in listas.municipios" :key="o.codigo">
                                    <option :value="o.codigo" x-text="o.nombre" :selected="o.codigo === sel.municipio"></option>
                                </template>
                            </select>
                        </div>
                        <div>
                            <x-input-label for="j-entidad" value="Entidad" />
                            <select id="j-entidad" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" x-model="sel.entidad" x-on:change="elegir('entidad')" x-bind:disabled="!sel.municipio">
                                <option value="">Elija…</option>
                                <template x-for="o in listas.entidades" :key="o.codigo">
                                    <option :value="o.codigo" x-text="o.nombre" :selected="o.codigo === sel.entidad"></option>
                                </template>
                            </select>
                        </div>
                        <div>
                            <x-input-label for="j-especialidad" value="Especialidad" />
                            <select id="j-especialidad" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" x-model="sel.especialidad" x-on:change="elegir('especialidad')" x-bind:disabled="!sel.entidad">
                                <option value="">Elija…</option>
                                <template x-for="o in listas.especialidades" :key="o.codigo">
                                    <option :value="o.codigo" x-text="o.nombre" :selected="o.codigo === sel.especialidad"></option>
                                </template>
                            </select>
                        </div>
                        <div>
                            <x-input-label for="j-texto" value="Despacho" />
                            <input id="j-texto" type="search" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm"
                                   placeholder="Buscar por nombre (p. ej. 003 civil municipal)" x-model="texto" x-on:input.debounce.400ms="buscar()" autocomplete="off">
                            <select id="j-despacho" class="mt-2 block w-full border-gray-300 rounded-md shadow-sm text-sm" x-model="codigo" size="6">
                                <template x-for="o in despachosVisibles()" :key="o.codigo">
                                    <option :value="o.codigo" x-text="o.nombre" :selected="o.codigo === codigo"></option>
                                </template>
                            </select>
                            <p class="mt-1 text-xs text-gray-500" x-show="buscando">Buscando…</p>
                            <p class="mt-1 text-xs text-gray-500" x-show="!buscando && listas.despachos.length === 0">
                                Elija los filtros de arriba o escriba al menos 3 letras del nombre.
                            </p>
                        </div>
                    </div>

                    <p class="mt-3 text-sm text-green-700" x-show="elegido()">Juzgado actual: <strong x-text="elegido()"></strong></p>
                    <p class="mt-3 text-xs text-gray-500">Es opcional: si no lo sabe, registre el caso igual y la Rama Judicial (CPNU) nos dirá el juzgado.</p>
                    <p class="mt-2 text-sm text-red-600" x-show="error" x-text="error"></p>
                </div>
                <x-input-error :messages="$errors->get('cod_despacho_confirmado')" class="mt-2" />

                <div class="mt-4">
                    <x-input-label for="alias" value="Alias (opcional)" />
                    <x-text-input id="alias" name="alias" type="text" class="mt-1 block w-full" :value="old('alias')" />
                    <x-input-error :messages="$errors->get('alias')" class="mt-2" />
                </div>
                <div class="mt-6">
                    <x-primary-button>Seguir caso</x-primary-button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
