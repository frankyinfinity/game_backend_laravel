<div class="card card-outline card-success mb-4">
    <div class="card-header py-2 d-flex align-items-center justify-content-between">
        <strong><i class="fas fa-th"></i> Mappa regioni del pianeta</strong>
        <div class="d-flex align-items-center">
            <span id="prg_planet_state" class="badge badge-{{ $planet->state === \App\Models\Planet::STATE_COMPLETED ? 'success' : 'secondary' }} mr-2" title="Stato pianeta">{{ $planet->state === \App\Models\Planet::STATE_COMPLETED ? 'Completato' : 'Creato' }}</span>
            <button type="button" id="prg_create_all" class="btn btn-success btn-sm mr-2" style="display:none"><i class="fas fa-th"></i> Crea tutte le regioni</button>
            <button type="button" id="prg_complete_all" class="btn btn-primary btn-sm mr-2" style="display:none"><i class="fas fa-check-double"></i> Completa tutte</button>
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
                return '<a href="' + showUrl.replace('__ID__', reg.id) + '" class="prg_cell border position-relative d-block overflow-hidden" ' +
                    'title="' + esc(reg.name) + ' (' + x + ', ' + y + ') - ' + esc(stLbl) + '" ' +
                    'style="' + cellStyle + 'background:#1a1a2e">' + inner + badge + '</a>';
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

        drawGrid();
        startPolling();
    });
</script>
