@extends('adminlte::page')

@section('title', 'Pianeta')

@section('content_header')@stop

@section('content')
<div class="card card-primary card-outline card-tabs">
    <div class="card-header p-0 pt-1 border-bottom-0">
        <ul class="nav nav-tabs" id="planet-tabs" role="tablist">
            <li class="nav-item">
                <a class="nav-link active" id="tab-informazioni-link" data-toggle="pill" href="#tab-informazioni" role="tab"
                    aria-controls="tab-informazioni" aria-selected="true">Informazioni Principali</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" id="tab-regioni-link" data-toggle="pill" href="#tab-regioni" role="tab"
                    aria-controls="tab-regioni" aria-selected="false">Regioni</a>
            </li>
        </ul>
    </div>

    <div class="card-body">
        <div class="tab-content" id="planet-tabs-content">

            <!-- TAB INFORMAZIONI PRINCIPALI -->
            <div class="tab-pane fade show active" id="tab-informazioni" role="tabpanel"
                aria-labelledby="tab-informazioni-link">
                <div class="row">
                    <div class="col-12">
                        <label for="name">Nome</label>
                        <div class="input-group mb-3">
                            <div class="input-group-prepend">
                                <span class="input-group-text"><i class="fas fa-font"></i></span>
                            </div>
                            <input type="text" id="name" name="name" class="form-control" value="{{$planet->name}}" placeholder="Nome" disabled>
                        </div>
                    </div>
                    <div class="col-12">
                        <label>Stato</label>
                        <div class="mb-3">
                            <span class="badge badge-{{ $planet->state === \App\Models\Planet::STATE_COMPLETED ? 'success' : 'secondary' }}" style="font-size:14px;padding:8px 12px">
                                {{ $planet->state === \App\Models\Planet::STATE_COMPLETED ? 'Completato' : 'Creato' }}
                            </span>
                        </div>
                    </div>
                    <div class="col-12">
                        <label>Colore</label>
                        <div class="mb-3 d-flex align-items-center">
                            <span style="display:inline-block;width:28px;height:28px;border-radius:6px;border:1px solid #999;background:{{ $planet->rgb ? 'rgb(' . $planet->rgb . ')' : '#cccccc' }}"></span>
                            <span class="ml-2 text-muted">{{ $planet->rgb ?? '—' }}</span>
                        </div>
                    </div>
                    <div class="col-12">
                        <label for="description">Descrizione</label>
                        <div class="form-group">
                            <textarea class="form-control" rows="4" id="description" name="description" disabled>{{$planet->description}}</textarea>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="row">
                            <div class="col-4">
                                <a href="{{route('planets.edit', [$planet->id])}}">
                                    <button type="button" class="btn btn-primary btn-block btn-sm"><i class="fa fa-edit"></i> Modifica</button>
                                </a>
                            </div>
                            <div class="col-4">
                                <a href="{{ $star ? route('stars.show', [$star->id]) . '#tab-pianeti' : route('planets.index') }}">
                                    <button type="button" class="btn btn-danger btn-block btn-sm"><i class="fa fa-backward"></i> {{ $star ? 'Torna alla Stella' : 'Indietro' }}</button>
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB REGIONI -->
            <div class="tab-pane fade" id="tab-regioni" role="tabpanel" aria-labelledby="tab-regioni-link">
                <div class="card card-outline card-info mb-4">
                    <div class="card-header py-2">
                        <strong><i class="fas fa-map-marked-alt"></i> Impostazioni regioni del pianeta</strong>
                    </div>
                    <div class="card-body">
                        <form id="prg_settings_form" method="POST" action="{{ route('planets.update', [$planet->id]) }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="name" value="{{ $planet->name }}">
                            <input type="hidden" name="description" value="{{ $planet->description }}">
                            <div class="row">
                                <div class="col-md-4">
                                    <label for="planet_region_width">Larghezza regione</label>
                                    <div class="input-group mb-3">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fas fa-arrows-alt-h"></i></span>
                                        </div>
                                        <input type="number" min="0" id="planet_region_width" name="planet_region_width" class="form-control" value="{{ $planet->planet_region_width ?? 0 }}" placeholder="es. 256">
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <label for="planet_region_height">Altezza regione</label>
                                    <div class="input-group mb-3">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fas fa-arrows-alt-v"></i></span>
                                        </div>
                                        <input type="number" min="0" id="planet_region_height" name="planet_region_height" class="form-control" value="{{ $planet->planet_region_height ?? 0 }}" placeholder="es. 256">
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <label for="planet_climate_id">Clima</label>
                                    <select id="planet_climate_id" name="planet_climate_id" class="form-control mb-3">
                                        <option value="">-- Nessun clima --</option>
                                        @foreach($climates as $climate)
                                            <option value="{{ $climate->id }}" {{ $planet->planet_climate_id == $climate->id ? 'selected' : '' }}>{{ $climate->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-4 offset-md-8">
                                    <button type="submit" class="btn btn-primary btn-block btn-sm"><i class="fa fa-save"></i> Salva impostazioni</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
                @include('planet.region.grid')
            </div>

        </div>
    </div>
</div>
@stop

@section('js')
    @parent
    <script>
        $(document).ready(function () {
            // Attiva il tab indicato nell'hash dell'URL (es. #tab-regioni)
            if (window.location.hash) {
                var tab = $('a[data-toggle="pill"][href="' + window.location.hash + '"]');
                if (tab.length) tab.tab('show');
            }
        });
    </script>
@stop
