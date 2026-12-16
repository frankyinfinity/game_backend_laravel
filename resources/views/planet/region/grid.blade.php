<div class="card card-outline card-success mb-4">
    <div class="card-header py-2 d-flex align-items-center justify-content-between">
        <strong><i class="fas fa-th"></i> Mappa regioni del pianeta</strong>
        <div class="d-flex align-items-center">
            <span id="prg_planet_state" class="badge badge-{{ $planet->state === \App\Models\Planet::STATE_COMPLETED ? 'success' : 'secondary' }} mr-2" title="Stato pianeta">{{ $planet->state === \App\Models\Planet::STATE_COMPLETED ? 'Completato' : 'Creato' }}</span>
            <button type="button" id="prg_create_all" class="btn btn-success btn-sm mr-2" style="display:none"><i class="fas fa-th"></i> Crea tutte le regioni</button>
            <button type="button" id="prg_world_random" class="btn btn-warning btn-sm mr-2" style="display:none"><i class="fas fa-dice"></i> Genera mondo random</button>
            <button type="button" id="prg_complete_all" class="btn btn-primary btn-sm mr-2" style="display:none"><i class="fas fa-check-double"></i> Completa tutte</button>
            <div class="custom-control custom-switch mr-2" title="Mostra/nascondi i simboli dei generatori sulle regioni">
                <input type="checkbox" class="custom-control-input" id="prg_show_generators">
                <label class="custom-control-label" for="prg_show_generators" style="font-size:12px">Generatori</label>
            </div>
            <small class="text-muted" id="prg_grid_info"></small>
        </div>
    </div>
    <div class="card-body">
        <div id="prg_no_size" class="alert alert-info mb-0" style="display:none">
            <i class="fas fa-info-circle"></i> Imposta <strong>Larghezza regione</strong> e <strong>Altezza regione</strong> qui sopra per generare la griglia del pianeta.
        </div>
        <div id="prg_grid_wrap" style="overflow:auto;max-width:100%">
            @php
                $gridW = max(0, (int) $planet->planet_region_width);
                $gridH = max(0, (int) $planet->planet_region_height);
                // La cella ha le proporzioni dell'immagine della regione (4px per tile)
                $cellW = max(24, $gridW * 4);
                $cellH = max(24, $gridH * 4);
                $stateColors = [0 => 'warning', 1 => 'info', 2 => 'success'];
                $stateLabels = [0 => 'Creato', 1 => 'Immagine Generata', 2 => 'Completato'];
                $stateIcons  = [0 => 'fa-pen', 1 => 'fa-image', 2 => 'fa-check'];
            @endphp
            @for($y = 0; $y < $gridH; $y++)
                <div class="d-flex">
                    @for($x = 0; $x < $gridW; $x++)
                        @php
                            $reg = $regionsByPos[$x . '_' . $y] ?? null;
                            $img = $reg ? ($reg->modified_image ?: $reg->original_image) : null;
                            $stCol = $stateColors[$reg->state ?? -1] ?? 'secondary';
                            $stLbl = $stateLabels[$reg->state ?? -1] ?? 'Sconosciuto';
                            $stIco = $stateIcons[$reg->state ?? -1] ?? 'fa-question';
                        @endphp
                        @if($reg)
                            <a href="{{ route('regions.show', [$reg->id]) }}" class="prg_cell border position-relative d-block overflow-hidden"
                               title="{{ $reg->name }} ({{ $x }}, {{ $y }}) - {{ $stLbl }}"
                               style="flex:0 0 {{ $cellW }}px;width:{{ $cellW }}px;height:{{ $cellH }}px;background:#1a1a2e">
                                <span class="d-flex align-items-center justify-content-center w-100 h-100 text-center text-white" style="font-size:8px;line-height:1;padding:2px;word-break:break-all">{{ $reg->name }}</span>
                                @if($img)
                                    <img src="/storage/map_tiles/{{ $reg->id }}/{{ $img }}?v={{ urlencode($reg->updated_at) }}" alt="{{ $reg->name }}" style="position:absolute;top:0;left:0;width:100%;height:100%;display:block" onerror="this.remove()">
                                @endif
                                <span class="badge badge-{{ $stCol }}" title="{{ $stLbl }}" style="position:absolute;bottom:2px;right:2px;padding:2px 3px;font-size:7px;line-height:1;z-index:2"><i class="fas {{ $stIco }}"></i></span>
                            </a>
                        @else
                            <button type="button" class="prg_cell prg_add border btn btn-outline-secondary p-0"
                                    data-x="{{ $x }}" data-y="{{ $y }}" title="Aggiungi regione in ({{ $x }}, {{ $y }})"
                                    style="flex:0 0 {{ $cellW }}px;width:{{ $cellW }}px;height:{{ $cellH }}px;background:#f4f6f9">
                                <i class="fas fa-plus text-muted"></i>
                            </button>
                        @endif
                    @endfor
                </div>
            @endfor
        </div>
        <small class="text-muted d-block mt-2" id="prg_hint" style="display:none"><i class="fas fa-mouse-pointer"></i> Clicca "+" per creare una regione in quella posizione, o una cella occupata per aprire la regione.</small>
        <div id="prg_legend" class="mt-1" style="display:none">
            <small class="text-muted mr-2">Stato:</small>
            <span class="badge badge-warning"><i class="fas fa-pen"></i> Creato</span>
            <span class="badge badge-info"><i class="fas fa-image"></i> Immagine Generata</span>
            <span class="badge badge-success"><i class="fas fa-check"></i> Completato</span>
        </div>
    </div>
</div>

<!-- MODAL CREAZIONE REGIONE -->
<div class="modal fade" id="prg_modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title"><i class="fas fa-map-marked-alt"></i> Nuova regione</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <form id="prg_modal_form" method="POST" action="{{ route('regions.store') }}">
                @csrf
                <input type="hidden" name="planet_id" value="{{ $planet->id }}">
                <input type="hidden" name="pos_x" id="prg_pos_x" value="">
                <input type="hidden" name="pos_y" id="prg_pos_y" value="">
                <div class="modal-body">
                    <div class="mb-3">
                        <small class="text-muted">Posizione nella griglia</small><br>
                        <strong id="prg_pos_label"></strong><br>
                        <small class="text-muted">Dimensione: <span id="prg_dim_label"></span> tile (impostata dal pianeta)</small>
                    </div>
                    <div class="form-group mb-2">
                        <label for="prg_name" class="mb-1">Nome*</label>
                        <input type="text" id="prg_name" name="name" class="form-control bg-light" placeholder="Nome della regione" readonly required>
                    </div>
                    <div class="form-group mb-2">
                        <label for="prg_climate" class="mb-1">Clima*</label>
                        <select id="prg_climate" name="climate_id" class="form-control" required>
                            @foreach($climates as $climate)
                                <option value="{{ $climate->id }}" {{ $planet->planet_climate_id == $climate->id ? 'selected' : '' }}>{{ $climate->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group mb-0">
                        <label for="prg_desc" class="mb-1">Descrizione</label>
                        <textarea id="prg_desc" name="description" class="form-control" rows="3" placeholder="Descrizione (opzionale)"></textarea>
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal"><i class="fa fa-times"></i> Annulla</button>
                    <button type="submit" class="btn btn-success btn-sm" id="prg_submit"><i class="fa fa-plus"></i> Crea regione</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL GENERA MONDO RANDOM -->
<div class="modal fade" id="prg_world_modal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-xl" role="document" style="max-width:95vw">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title"><i class="fas fa-dice"></i> Genera mondo random</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="row">
                    <div class="col-md-5">
                        <div class="mb-2 d-flex align-items-center justify-content-between">
                            <small class="text-muted">Anteprima del mondo (grigio = quota, le immagini appaiono man mano che selezioni i tile)</small>
                            <button type="button" id="prg_world_regen" class="btn btn-outline-secondary btn-sm"><i class="fas fa-sync-alt"></i> Rigenera</button>
                        </div>
                        <div class="border rounded p-1 bg-dark" style="overflow:auto;max-height:70vh;max-width:100%">
                            <canvas id="prg_world_canvas" style="image-rendering:pixelated;display:block"></canvas>
                        </div>
                        <small class="text-muted d-block mt-1" id="prg_world_info"></small>
                    </div>
                    <div class="col-md-4">
                        <div class="d-flex align-items-center mb-2">
                            <label class="mb-0 mr-2" for="prg_world_bands_count">Fasce di quota:</label>
                            <input type="number" id="prg_world_bands_count" class="form-control form-control-sm" style="width:70px" min="1" max="12" value="3">
                        </div>
                        <small class="text-muted d-block mb-2">Assegna un Tile a ogni fascia di quota. Devi scegliere un tile per <strong>tutte</strong> le fasce prima di confermare. Usa "— Acqua —" per non creare tile/regioni.</small>
                        <div id="prg_world_bands"></div>
                    </div>
                    <div class="col-md-3">
                        <small class="text-muted d-block mb-2"><strong>Parametri generazione</strong></small>
                        <div class="form-group mb-2">
                            <label class="small mb-1">Algoritmo</label>
                            <select id="prg_world_algorithm" class="form-control form-control-sm">
                                <option value="perlin">Perlin (morbido)</option>
                                <option value="ridged">Ridged (montagne)</option>
                            </select>
                        </div>
                        <div class="form-group mb-2">
                            <label class="small mb-1">Scala feature <span class="text-muted" id="prg_world_scale_val"></span></label>
                            <input type="range" id="prg_world_scale" class="form-control-range" min="4" max="30" step="1" value="10">
                        </div>
                        <div class="form-group mb-2">
                            <label class="small mb-1">Dettaglio (ottave) <span class="text-muted" id="prg_world_octaves_val"></span></label>
                            <input type="range" id="prg_world_octaves" class="form-control-range" min="1" max="8" step="1" value="5">
                        </div>
                        <div class="form-group mb-2">
                            <label class="small mb-1">Warp (dominio) <span class="text-muted" id="prg_world_warp_val"></span></label>
                            <input type="range" id="prg_world_warp" class="form-control-range" min="0" max="15" step="0.5" value="6">
                        </div>
                        <div class="form-group mb-2">
                            <label class="small mb-1">Livello mare <span class="text-muted" id="prg_world_sea_val"></span></label>
                            <input type="range" id="prg_world_sea" class="form-control-range" min="0" max="0.9" step="0.05" value="0">
                        </div>
                        <div class="form-group mb-2">
                            <label class="small mb-1">Isola (falloff) <span class="text-muted" id="prg_world_falloff_val"></span></label>
                            <input type="range" id="prg_world_falloff" class="form-control-range" min="0" max="1" step="0.05" value="0">
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal"><i class="fa fa-times"></i> Annulla</button>
                <button type="button" class="btn btn-warning btn-sm" id="prg_world_confirm"><i class="fa fa-magic"></i> Genera mondo</button>
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {

        var PRG_TILE_PX = 4; // px per tile di regione: la cella ha le proporzioni dell'immagine
        var regions = @json($regionsByPos) || {};
        var imgBase = '/storage/map_tiles';
        var showUrl = '{{ route('regions.show', ['__ID__']) }}';
        var gridUrl = '{{ route('planets.regions-grid', [$planet->id]) }}';
        var pollTimer = null, pollCount = 0;
        var planetState = {{ (int) $planet->state }};
        var STATE_CREATED = {{ \App\Models\Planet::STATE_CREATED }};
        var STATE_COMPLETED = {{ \App\Models\Planet::STATE_COMPLETED }};
        var showGenerators = false;

        // Badge angolare per stato della regione (colore + icona)
        var stateColors = {0: 'warning', 1: 'info', 2: 'success'};
        var stateLabels = {0: 'Creato', 1: 'Immagine Generata', 2: 'Completato'};
        var stateIcons  = {0: 'fa-pen', 1: 'fa-image', 2: 'fa-check'};

        function esc(s) {
            return $('<div/>').text(String(s)).html();
        }

        // Stato pianeta: aggiorna variabile + badge header
        function setPlanetState(s) {
            planetState = Number(s);
            var $st = $('#prg_planet_state');
            if (planetState === STATE_COMPLETED) {
                $st.removeClass('badge-secondary').addClass('badge-success').text('Completato');
            } else {
                $st.removeClass('badge-success').addClass('badge-secondary').text('Creato');
            }
        }

        function gridDims() {
            return {
                w: Math.max(0, parseInt($('#planet_region_width').val(), 10) || 0),
                h: Math.max(0, parseInt($('#planet_region_height').val(), 10) || 0)
            };
        }

        // Dimensione cella = dimensione della regione in tile * PRG_TILE_PX (stessa per tutte le celle)
        function cellSize() {
            var d = gridDims();
            return { w: Math.max(24, d.w * PRG_TILE_PX), h: Math.max(24, d.h * PRG_TILE_PX) };
        }

        function cellHtml(x, y) {
            var cs = cellSize();
            var cellStyle = 'flex:0 0 ' + cs.w + 'px;width:' + cs.w + 'px;height:' + cs.h + 'px;';
            var reg = regions[x + '_' + y];
            if (reg) {
                var inner;
                var img = reg.modified_image || reg.original_image;
                var nameSpan = '<span class="d-flex align-items-center justify-content-center w-100 h-100 text-center text-white" style="font-size:8px;line-height:1;padding:2px;word-break:break-all">' + esc(reg.name) + '</span>';
                if (img) {
                    // Nome sotto, immagine sopra: se l'immagine non carica si rimuove e resta il nome.
                    // ?v=updated_at: cache-buster, updateTiles riscrive lo stesso filename dopo la modifica mappa
                    var imgUrl = imgBase + '/' + reg.id + '/' + img + '?v=' + encodeURIComponent(reg.updated_at || '0');
                    inner = nameSpan + '<img src="' + imgUrl + '" alt="' + esc(reg.name) + '" style="position:absolute;top:0;left:0;width:100%;height:100%;display:block" onerror="this.remove()">';
                } else {
                    inner = nameSpan;
                }
                var stCol = stateColors[reg.state] || 'secondary';
                var stLbl = stateLabels[reg.state] || 'Sconosciuto';
                var stIco = stateIcons[reg.state] || 'fa-question';
                var badge = '<span class="badge badge-' + stCol + '" title="' + esc(stLbl) + '" style="position:absolute;bottom:2px;right:2px;padding:2px 3px;font-size:7px;line-height:1;z-index:2"><i class="fas ' + stIco + '"></i></span>';
                var genBadges = '';
                if (showGenerators && reg.generator_symbols && reg.generator_symbols.length) {
                    genBadges = '<span style="position:absolute;top:2px;left:2px;display:flex;flex-wrap:wrap;gap:1px;z-index:2;max-width:90%">';
                    reg.generator_symbols.forEach(function (sym) {
                        genBadges += '<span class="badge badge-light" style="font-size:7px;padding:1px 2px;line-height:1;border:1px solid #333" title="Generatore ' + esc(sym) + '">' + esc(sym) + '</span>';
                    });
                    genBadges += '</span>';
                }
                return '<a href="' + showUrl.replace('__ID__', reg.id) + '" class="prg_cell border position-relative d-block overflow-hidden" ' +
                    'title="' + esc(reg.name) + ' (' + x + ', ' + y + ') - ' + esc(stLbl) + '" ' +
                    'style="' + cellStyle + 'background:#1a1a2e">' + inner + genBadges + badge + '</a>';
            }
            return '<button type="button" class="prg_cell prg_add border btn btn-outline-secondary p-0" ' +
                'data-x="' + x + '" data-y="' + y + '" title="Aggiungi regione in (' + x + ', ' + y + ')" ' +
                'style="' + cellStyle + 'background:#f4f6f9">' +
                '<i class="fas fa-plus text-muted"></i></button>';
        }

        // Se esiste almeno una regione dimensioni e clima del pianeta non sono piu' modificabili
        function updateSizeLock() {
            var locked = Object.keys(regions).length > 0;
            $('#planet_region_width, #planet_region_height')
                .prop('disabled', locked)
                .attr('title', locked ? 'Dimensioni bloccate: esistono gia\' regioni sul pianeta' : '');
            $('#planet_climate_id')
                .prop('disabled', locked)
                .attr('title', locked ? 'Clima bloccato: esistono gia\' regioni sul pianeta' : '');
        }

        function randomName(x, y) {
            return Math.random().toString(36).slice(2, 8).toUpperCase() + '_' + x + '_' + y;
        }

        function drawGrid() {
            updateSizeLock();
            var d = gridDims();
            $('#prg_grid_info').text('Griglia ' + d.w + ' x ' + d.h);
            $('#prg_no_size').toggle(d.w === 0 || d.h === 0);
            $('#prg_hint, #prg_legend').toggle(d.w > 0 && d.h > 0);
            var hasGrid = d.w > 0 && d.h > 0;
            var gridFull = hasGrid && Object.keys(regions).length === d.w * d.h;
            $('#prg_create_all').toggle(hasGrid && !gridFull);
            $('#prg_world_random').toggle(hasGrid);
            $('#prg_complete_all').toggle(gridFull && planetState === 0);

            var html = '';
            if (d.w > 0 && d.h > 0) {
                for (var y = 0; y < d.h; y++) {
                    html += '<div class="d-flex">';
                    for (var x = 0; x < d.w; x++) {
                        html += cellHtml(x, y);
                    }
                    html += '</div>';
                }
            }
            $('#prg_grid_wrap').html(html);
        }

        // Polling: finche' esistono regioni senza immagine (job in corso) ricarica la griglia
        function hasPendingImages() {
            return Object.keys(regions).some(function (k) {
                var r = regions[k];
                return r && !r.modified_image && !r.original_image;
            });
        }

        function fetchRegions() {
            $.getJSON(gridUrl, function (res) {
                regions = {};
                (res.regions || []).forEach(function (r) {
                    regions[r.pos_x + '_' + r.pos_y] = r;
                });
                drawGrid();
            }).fail(function () {
                clearInterval(pollTimer);
                pollTimer = null;
            });
        }

        function startPolling() {
            if (pollTimer) return;
            pollCount = 0;
            pollTimer = setInterval(function () {
                pollCount++;
                if (!hasPendingImages() || pollCount > 75) {
                    clearInterval(pollTimer);
                    pollTimer = null;
                    return;
                }
                fetchRegions();
            }, 4000);
        }

        // Ridisegna la griglia in tempo reale al cambio delle dimensioni
        $(document).on('input change', '#planet_region_width, #planet_region_height', drawGrid);

        // Toggle generatori: mostra/nascondi i simboli chimici sulle regioni
        $(document).on('change', '#prg_show_generators', function () {
            showGenerators = $(this).is(':checked');
            drawGrid();
        });

        // Salvataggio impostazioni via AJAX (senza reload)
        $(document).on('submit', '#prg_settings_form', function (e) {
            e.preventDefault();
            var $btn = $(this).find('button[type=submit]');
            var prevHtml = $btn.html();
            $btn.prop('disabled', true);
            $.ajax({
                url: this.action,
                type: 'POST',
                dataType: 'json',
                data: $(this).serialize(),
                success: function () {
                    $btn.html('<i class="fa fa-check"></i> Salvato');
                    setTimeout(function () { $btn.html(prevHtml).prop('disabled', false); }, 1200);
                },
                error: function (xhr) {
                    $btn.prop('disabled', false);
                    var msg = 'Errore nel salvataggio delle impostazioni.';
                    if (xhr.responseJSON && xhr.responseJSON.message) msg = xhr.responseJSON.message;
                    alert(msg);
                }
            });
        });

        // Click su cella libera: apre la modal con posizione preimpostata
        $(document).on('click', '.prg_add', function () {
            var x = $(this).data('x');
            var y = $(this).data('y');
            var d = gridDims();
            $('#prg_pos_x').val(x);
            $('#prg_pos_y').val(y);
            $('#prg_pos_label').text('(' + x + ', ' + y + ')');
            $('#prg_dim_label').text(d.w + ' x ' + d.h);
            var pc = $('#planet_climate_id').val();
            if (pc) $('#prg_climate').val(pc);
            $('#prg_name').val(randomName(x, y));
            $('#prg_desc').val('');
            $('#prg_modal').modal('show');
            setTimeout(function () { $('#prg_name').focus(); }, 400);
        });

        // Creazione regione via AJAX: aggiorna la griglia senza reload
        $('#prg_modal_form').on('submit', function (e) {
            e.preventDefault();
            var $btn = $('#prg_submit').prop('disabled', true);
            $.ajax({
                url: this.action,
                type: 'POST',
                dataType: 'json',
                data: $(this).serialize(),
                success: function (res) {
                    var reg = res.region;
                    regions[reg.pos_x + '_' + reg.pos_y] = reg;
                    $('#prg_modal').modal('hide');
                    if (planetState === STATE_COMPLETED) setPlanetState(STATE_CREATED); // nuova regione su pianeta completato -> CREATED
                    drawGrid();
                    startPolling();
                },
                error: function (xhr) {
                    var msg = 'Errore nella creazione della regione.';
                    if (xhr.responseJSON && xhr.responseJSON.message) msg = xhr.responseJSON.message;
                    alert(msg);
                },
                complete: function () {
                    $btn.prop('disabled', false);
                }
            });
        });

        // Creazione massiva di tutte le regioni mancanti
        $(document).on('click', '#prg_create_all', function () {
            var d = gridDims();
            if (d.w === 0 || d.h === 0) {
                alert('Imposta prima Larghezza e Altezza regione.');
                return;
            }
            var missing = (d.w * d.h) - Object.keys(regions).length;
            if (missing <= 0) {
                alert('Tutte le celle sono gia occupate.');
                return;
            }
            var $btn = $(this);
            $btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Creazione ' + missing + ' regioni...');
            // Polling live: le celle appaiono man mano che il server crea le regioni
            var livePoll = setInterval(fetchRegions, 2000);
            $.ajax({
                url: '{{ route('regions.store-all') }}',
                type: 'POST',
                dataType: 'json',
                data: {
                    _token: '{{ csrf_token() }}',
                    planet_id: {{ $planet->id }},
                    climate_id: $('#planet_climate_id').val()
                },
                success: function (res) {
                    if (typeof $.notify === 'function') {
                        $.notify({title: 'OK', message: 'Create ' + (res.created || 0) + ' regioni.'}, {type: 'success'});
                    }
                    if ((res.created || 0) > 0 && planetState === STATE_COMPLETED) setPlanetState(STATE_CREATED);
                },
                error: function (xhr) {
                    alert((xhr.responseJSON && xhr.responseJSON.message) || 'Errore nella creazione massiva.');
                },
                complete: function () {
                    clearInterval(livePoll);
                    $btn.prop('disabled', false).html('<i class="fas fa-th"></i> Crea tutte le regioni');
                    fetchRegions();
                    startPolling(); // continua a seguire i job immagini
                }
            });
        });

        // Completa tutte le regioni (visibile solo a griglia piena)
        $(document).on('click', '#prg_complete_all', function () {
            var $btn = $(this);
            $btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Completamento...');
            $.ajax({
                url: '{{ route('regions.complete-all') }}',
                type: 'POST',
                dataType: 'json',
                data: {
                    _token: '{{ csrf_token() }}',
                    planet_id: {{ $planet->id }}
                },
                success: function (res) {
                    var msg = 'Completate ' + (res.completed || 0) + ' regioni.';
                    if (res.skipped) msg += ' ' + res.skipped + ' saltate (immagini non ancora generate).';
                    if (typeof $.notify === 'function') {
                        $.notify({title: 'OK', message: msg}, {type: 'success'});
                    } else {
                        alert(msg);
                    }
                    setPlanetState(res.planet_state);
                    setTimeout(function () { location.reload(); }, 800);
                },
                error: function (xhr) {
                    alert((xhr.responseJSON && xhr.responseJSON.message) || 'Errore nel completamento massivo.');
                },
                complete: function () {
                    $btn.prop('disabled', false).html('<i class="fas fa-check-double"></i> Completa tutte');
                }
            });
        });

        // ============ GENERA MONDO RANDOM ============
        var worldPreviewUrl = '{{ route('regions.world-preview', [$planet->id]) }}';
        var worldGenerateUrl = '{{ route('regions.world-generate', [$planet->id]) }}';
        var worldToken = null;
        var worldTiles = [];
        var worldBands = 3;
        var worldData = null;
        var worldHoverBand = -1;

        function worldBandGray(i) {
            // fascia 0 = più scura (quota bassa), fascia N-1 = più chiara
            return Math.round(255 * (i + 0.5) / worldBands);
        }

        function worldTileOptions() {
            // Nessun default: l'utente deve scegliere. "— Scegli —" e' placeholder disabilitato.
            var html = '<option value="" disabled selected>— Scegli —</option>' +
                '<option value="acqua">— Acqua —</option>';
            worldTiles.forEach(function (t) {
                html += '<option value="' + t.id + '">' + esc(t.name) + '</option>';
            });
            return html;
        }

        function worldRenderBands() {
            var html = '';
            for (var i = 0; i < worldBands; i++) {
                var from = (i / worldBands * 100).toFixed(0);
                var to = ((i + 1) / worldBands * 100).toFixed(0);
                // Gradiente grigio coerente con la quota della fascia
                var g0 = Math.round((i / worldBands) * 255);
                var g1 = Math.round(((i + 1) / worldBands) * 255);
                var grad = 'linear-gradient(to right, rgb(' + g0 + ',' + g0 + ',' + g0 + '), rgb(' + g1 + ',' + g1 + ',' + g1 + '))';
                html += '<div class="d-flex align-items-center mb-2 p-2 border rounded prg_world_band_row" data-band="' + i + '" style="cursor:pointer">' +
                    '<span class="mr-2" style="width:28px;height:28px;display:inline-block;background:' + grad + ';border:1px solid #999"></span>' +
                    '<div class="flex-grow-1 mr-2">' +
                        '<small class="text-muted d-block">Fascia ' + (i + 1) + ' (quota ' + from + '%–' + to + '%)</small>' +
                        '<select class="form-control form-control-sm prg_world_band_tile" data-band="' + i + '">' + worldTileOptions() + '</select>' +
                    '</div>' +
                    '</div>';
            }
            $('#prg_world_bands').html(html);
        }

        var WORLD_WATER_COLOR = '#16324f'; // blu scuro per "Acqua" (nessun tile)

        // Legge le selezioni fascia->tile: state = 'empty' | 'acqua' | 'tile'
        function worldBandSelections() {
            var sel = [];
            for (var i = 0; i < worldBands; i++) {
                var raw = $('.prg_world_band_tile[data-band="' + i + '"]').val();
                if (raw === '' || raw === null || raw === undefined) {
                    sel.push({ state: 'empty', tileId: null, color: null });
                } else if (raw === 'acqua') {
                    sel.push({ state: 'acqua', tileId: null, color: null });
                } else {
                    var tileId = parseInt(raw, 10);
                    var t = worldTiles.find(function (tt) { return String(tt.id) === String(tileId); });
                    sel.push({ state: 'tile', tileId: tileId, color: t ? t.color : null });
                }
            }
            return sel;
        }

        function worldHexToRgb(hex) {
            if (!hex) return null;
            hex = String(hex).replace('#', '');
            if (hex.length === 3) hex = hex.split('').map(function (c) { return c + c; }).join('');
            if (hex.length !== 6) return null;
            var n = parseInt(hex, 16);
            return { r: (n >> 16) & 255, g: (n >> 8) & 255, b: n & 255 };
        }

        function worldHslToRgb(h, s, l) {
            h /= 360;
            function hue2rgb(p, q, t) {
                if (t < 0) t += 1;
                if (t > 1) t -= 1;
                if (t < 1 / 6) return p + (q - p) * 6 * t;
                if (t < 1 / 2) return q;
                if (t < 2 / 3) return p + (q - p) * (2 / 3 - t) * 6;
                return p;
            }
            var q = l < 0.5 ? l * (1 + s) : l + s - l * s;
            var p = 2 * l - q;
            return {
                r: Math.round(hue2rgb(p, q, h + 1 / 3) * 255),
                g: Math.round(hue2rgb(p, q, h) * 255),
                b: Math.round(hue2rgb(p, q, h - 1 / 3) * 255)
            };
        }

        // Colore distinto per fascia (hue distribuito sul cerchio)
        function worldBandColorRGB(i) {
            var hue = Math.round((i / worldBands) * 360);
            return worldHslToRgb(hue, 0.62, 0.5);
        }

        function worldBandCss(i) {
            var hue = Math.round((i / worldBands) * 360);
            return 'hsl(' + hue + ', 62%, 50%)';
        }

        // Scala tile della mappa sotto la modal: PRG_TILE_PX = 4 px per tile
        var WORLD_TILE_PX = 4;
        var worldTileCanvasCache = {}; // tileId -> {canvas, ready}

        // Carica (una volta) l'immagine di un tile su canvas zoom x zoom
        function worldLoadTileCanvas(tileId, done) {
            if (worldTileCanvasCache[tileId] && worldTileCanvasCache[tileId].ready) {
                done(worldTileCanvasCache[tileId]);
                return;
            }
            var entry = worldTileCanvasCache[tileId] || { canvas: null, ready: false };
            worldTileCanvasCache[tileId] = entry;
            var img = new Image();
            img.onload = function () {
                var c = document.createElement('canvas');
                c.width = WORLD_TILE_PX;
                c.height = WORLD_TILE_PX;
                var cx = c.getContext('2d');
                cx.imageSmoothingEnabled = false;
                cx.drawImage(img, 0, 0, WORLD_TILE_PX, WORLD_TILE_PX);
                entry.canvas = c;
                entry.ready = true;
                done(entry);
            };
            img.onerror = function () {
                // Fallback: riempie con il colore del tile
                var t = worldTiles.find(function (tt) { return String(tt.id) === String(tileId); });
                var c = document.createElement('canvas');
                c.width = WORLD_TILE_PX;
                c.height = WORLD_TILE_PX;
                var cx = c.getContext('2d');
                cx.fillStyle = (t && t.color) ? t.color : '#888888';
                cx.fillRect(0, 0, WORLD_TILE_PX, WORLD_TILE_PX);
                entry.canvas = c;
                entry.ready = true;
                done(entry);
            };
            img.src = '/storage/tiles/' + tileId + '.png';
        }

        // Disegna griglie: tile (sottile) + regioni (grigio, senza rosso)
        function worldDrawGrids(ctx, pw, ph, cw, ch) {
            var zoom = WORLD_TILE_PX;
            // Griglia interna tile
            ctx.strokeStyle = 'rgba(255,255,255,0.16)';
            ctx.lineWidth = 1;
            ctx.beginPath();
            for (var tx = 0; tx <= pw; tx++) {
                var gx = Math.round(tx * zoom) + 0.5;
                ctx.moveTo(gx, 0);
                ctx.lineTo(gx, ch);
            }
            for (var ty = 0; ty <= ph; ty++) {
                var gy = Math.round(ty * zoom) + 0.5;
                ctx.moveTo(0, gy);
                ctx.lineTo(cw, gy);
            }
            ctx.stroke();

            // Griglia regioni (grigio chiaro, spesso)
            var rgw = worldData.region_grid_w, rgh = worldData.region_grid_h;
            if (rgw > 0 && rgh > 0) {
                var cellW = cw / rgw, cellH = ch / rgh;
                ctx.lineWidth = 3;
                ctx.strokeStyle = 'rgba(255,255,255,0.75)';
                ctx.beginPath();
                for (var gx2 = 0; gx2 <= rgw; gx2++) {
                    var px2 = Math.round(gx2 * cellW) + 0.5;
                    ctx.moveTo(px2, 0);
                    ctx.lineTo(px2, ch);
                }
                for (var gy2 = 0; gy2 <= rgh; gy2++) {
                    var py2 = Math.round(gy2 * cellH) + 0.5;
                    ctx.moveTo(0, py2);
                    ctx.lineTo(cw, py2);
                }
                ctx.stroke();
            }
        }

        function worldBandIndexAt(gray, x, y) {
            var v = gray[y] && gray[y][x] !== undefined ? gray[y][x] : 0;
            var e = v / 255;
            var bi = Math.floor(e * worldBands);
            if (bi < 0) bi = 0;
            if (bi > worldBands - 1) bi = worldBands - 1;
            return bi;
        }

        // Vista ibrida: fasce non scelte = grigio (quota), acqua = blu, tile scelti = immagine
        function worldDrawHybrid(ctx, pw, ph, cw, ch, bands) {
            var zoom = WORLD_TILE_PX;
            var waterRgb = worldHexToRgb(WORLD_WATER_COLOR);
            var gray = worldData.grayscale;

            var render = function () {
                for (var y = 0; y < ph; y++) {
                    for (var x = 0; x < pw; x++) {
                        var bi = worldBandIndexAt(gray, x, y);
                        var b = bands[bi];
                        var px = x * zoom, py = y * zoom;
                        if (b.state === 'tile') {
                            var entry = worldTileCanvasCache[b.tileId];
                            if (entry && entry.ready && entry.canvas) {
                                ctx.drawImage(entry.canvas, px, py);
                            } else {
                                var col = b.color ? worldHexToRgb(b.color) : waterRgb;
                                ctx.fillStyle = 'rgb(' + col.r + ',' + col.g + ',' + col.b + ')';
                                ctx.fillRect(px, py, zoom, zoom);
                            }
                        } else if (b.state === 'acqua') {
                            ctx.fillStyle = WORLD_WATER_COLOR;
                            ctx.fillRect(px, py, zoom, zoom);
                        } else {
                            // empty: scala di griggio = quota
                            var v = gray[y] && gray[y][x] !== undefined ? gray[y][x] : 0;
                            ctx.fillStyle = 'rgb(' + v + ',' + v + ',' + v + ')';
                            ctx.fillRect(px, py, zoom, zoom);
                        }
                        // Evidenzia i tile della fascia in hover
                        if (worldHoverBand === bi) {
                            ctx.strokeStyle = 'rgba(255,255,0,0.95)';
                            ctx.lineWidth = 1;
                            ctx.strokeRect(px + 0.5, py + 0.5, zoom - 1, zoom - 1);
                        }
                    }
                }
                worldDrawGrids(ctx, pw, ph, cw, ch);
                worldUpdateInfo(pw, ph, cw, ch);
            };

            // Carica le immagini dei tile selezionati
            var distinct = {};
            bands.forEach(function (b) { if (b.state === 'tile' && b.tileId) distinct[b.tileId] = true; });
            var ids = Object.keys(distinct);
            if (ids.length === 0) { render(); return; }
            var pending = ids.length;
            ids.forEach(function (id) {
                worldLoadTileCanvas(id, function () {
                    pending--;
                    if (pending === 0) render();
                });
            });
        }

        function worldUpdateInfo(pw, ph, cw, ch) {
            $('#prg_world_info').text('Mondo ' + worldData.world_w + '×' + worldData.world_h + ' tile · griglia ' + worldData.region_grid_w + '×' + worldData.region_grid_h + ' regioni · anteprima ' + pw + '×' + ph + ' tile (' + cw + '×' + ch + ' px)');
        }

        function worldDrawCanvas() {
            if (!worldData) return;
            var canvas = document.getElementById('prg_world_canvas');
            var ctx = canvas.getContext('2d');
            var pw = worldData.preview_w, ph = worldData.preview_h; // 1px per tile
            var zoom = WORLD_TILE_PX;
            var cw = pw * zoom, ch = ph * zoom;
            canvas.width = cw;
            canvas.height = ch;
            canvas.style.width = cw + 'px';
            canvas.style.height = ch + 'px';
            ctx.imageSmoothingEnabled = false;

            var bands = worldBandSelections();
            worldDrawHybrid(ctx, pw, ph, cw, ch, bands);
        }

        function worldGetParams() {
            return {
                algorithm: $('#prg_world_algorithm').val(),
                scale: parseFloat($('#prg_world_scale').val()),
                octaves: parseInt($('#prg_world_octaves').val(), 10),
                warp_strength: parseFloat($('#prg_world_warp').val()),
                sea_level: parseFloat($('#prg_world_sea').val()),
                island_falloff: parseFloat($('#prg_world_falloff').val())
            };
        }

        function worldLoadPreview(resetBands) {
            if (resetBands === undefined) resetBands = false;
            // Salva le selezioni fasce per ripristinarle dopo il reload
            var saved = [];
            for (var i = 0; i < worldBands; i++) {
                saved.push($('.prg_world_band_tile[data-band="' + i + '"]').val() || '');
            }
            var $btn = $('#prg_world_random').prop('disabled', true);
            $.ajax({
                url: worldPreviewUrl,
                type: 'GET',
                dataType: 'json',
                data: worldGetParams(),
                success: function (res) {
                    if (!res.success) {
                        alert(res.message || 'Errore generazione anteprima.');
                        return;
                    }
                    worldToken = res.token;
                    worldData = res;
                    worldTiles = res.tiles || [];
                    if (resetBands) {
                        worldBands = 3;
                        $('#prg_world_bands_count').val(3);
                    }
                    worldRenderBands();
                    // Ripristina le selezioni fasce
                    for (var i = 0; i < worldBands && i < saved.length; i++) {
                        if (saved[i]) {
                            $('.prg_world_band_tile[data-band="' + i + '"]').val(saved[i]);
                        }
                    }
                    worldDrawCanvas();
                    $('#prg_world_modal').modal('show');
                },
                error: function (xhr) {
                    alert((xhr.responseJSON && xhr.responseJSON.message) || 'Errore generazione anteprima.');
                },
                complete: function () {
                    $btn.prop('disabled', false);
                }
            });
        }

        $(document).on('click', '#prg_world_random', function () {
            var d = gridDims();
            if (d.w === 0 || d.h === 0) {
                alert('Imposta prima Larghezza e Altezza regione.');
                return;
            }
            worldLoadPreview(true);
        });

        $(document).on('click', '#prg_world_regen', function () {
            worldLoadPreview(false);
        });

        // Ridisegna l'anteprima colorata quando cambia il tile di una fascia
        $(document).on('change', '.prg_world_band_tile', function () {
            worldDrawCanvas();
        });

        // Hover su una fascia: evidenzia i tile corrispondenti
        $(document).on('mouseenter', '.prg_world_band_row', function () {
            worldHoverBand = parseInt($(this).data('band'), 10);
            worldDrawCanvas();
        });
        $(document).on('mouseleave', '.prg_world_band_row', function () {
            worldHoverBand = -1;
            worldDrawCanvas();
        });

        // Cambia il numero di fasce di quota (default 3)
        $(document).on('change input', '#prg_world_bands_count', function () {
            var n = parseInt($(this).val(), 10);
            if (isNaN(n)) n = 3;
            n = Math.max(1, Math.min(12, n));
            $(this).val(n);
            worldBands = n;
            worldRenderBands();
            worldDrawCanvas();
        });

        // Parametri generazione: aggiorna label e rigenera anteprima (preserva fasce)
        function worldUpdateParamLabels() {
            $('#prg_world_scale_val').text($('#prg_world_scale').val());
            $('#prg_world_octaves_val').text($('#prg_world_octaves').val());
            $('#prg_world_warp_val').text($('#prg_world_warp').val());
            $('#prg_world_sea_val').text($('#prg_world_sea').val());
            $('#prg_world_falloff_val').text($('#prg_world_falloff').val());
        }
        worldUpdateParamLabels();
        $(document).on('input change', '#prg_world_scale, #prg_world_octaves, #prg_world_warp, #prg_world_sea, #prg_world_falloff', function () {
            worldUpdateParamLabels();
            if (worldData) {
                worldLoadPreview(false);
            }
        });
        $(document).on('change', '#prg_world_algorithm', function () {
            if (worldData) {
                worldLoadPreview(false);
            }
        });

        $(document).on('click', '#prg_world_confirm', function () {
            if (!worldToken) {
                alert('Genera prima l\'anteprima.');
                return;
            }
            var bands = [];
            for (var i = 0; i < worldBands; i++) {
                var raw = $('.prg_world_band_tile[data-band="' + i + '"]').val();
                if (raw === '' || raw === null || raw === undefined) {
                    alert('Devi scegliere un tile per tutte le ' + worldBands + ' fasce di quota.');
                    return;
                }
                var tileId = (raw === 'acqua') ? null : parseInt(raw, 10);
                bands.push({ min: i / worldBands, max: (i + 1) / worldBands, tile_id: tileId });
            }
            var $btn = $(this).prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Generazione...');
            $.ajax({
                url: worldGenerateUrl,
                type: 'POST',
                dataType: 'json',
                data: {
                    _token: '{{ csrf_token() }}',
                    token: worldToken,
                    bands: bands,
                    climate_id: $('#planet_climate_id').val()
                },
                success: function (res) {
                    if (typeof $.notify === 'function') {
                        $.notify({ title: 'OK', message: res.message || 'Generazione mondo avviata.' }, { type: 'success' });
                    } else {
                        alert(res.message || 'Generazione mondo avviata.');
                    }
                    $('#prg_world_modal').modal('hide');
                    // Polling live: le regioni appaiono man mano che il job le crea
                    var livePoll = setInterval(fetchRegions, 2000);
                    setTimeout(function () { clearInterval(livePoll); }, 120000);
                    startPolling(); // segue anche le immagini
                },
                error: function (xhr) {
                    alert((xhr.responseJSON && xhr.responseJSON.message) || 'Errore nella generazione del mondo.');
                },
                complete: function () {
                    $btn.prop('disabled', false).html('<i class="fa fa-magic"></i> Genera mondo');
                }
            });
        });

        drawGrid();
        startPolling();
    });
</script>
