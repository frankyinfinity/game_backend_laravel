@extends('adminlte::page')

@section('title', 'Modifica Pianeta')

@section('content_header')@stop

@section('content')
<div class="card">
    <div class="card-header pb-0">
        <h4 class="mb-0">Modifica Pianeta</h5>
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('planets.update', [$planet->id]) }}">
            @csrf
            @method('PUT')
            <div class="row">
                <div class="col-12">
                    <label for="name">Nome*</label>
                    <div class="input-group mb-3">
                        <div class="input-group-prepend">
                          <span class="input-group-text"><i class="fas fa-font"></i></span>
                        </div>
                        <input type="text" id="name" name="name" class="form-control" value="{{$planet->name}}" placeholder="Nome" required>
                    </div>
                </div>
                <div class="col-12">
                    <label for="description">Descrizione</label>
                    <div class="form-group">
                        <textarea class="form-control" rows="4" id="description" name="description">{{$planet->description}}</textarea>
                    </div>
                </div>
                <div class="col-12">
                    <label for="rgb">Colore</label>
                    <div class="input-group mb-3">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fas fa-palette"></i></span>
                        </div>
                        <input type="color" id="rgb_picker" class="form-control" value="#ffdd44" style="padding:0.15rem;height:calc(1.5em + 0.5rem + 2px)">
                        <input type="hidden" id="rgb" name="rgb" value="{{ $planet->rgb ?? '' }}">
                        <div class="input-group-append">
                            <span class="input-group-text" id="rgb_value">{{ $planet->rgb ?? '' }}</span>
                        </div>
                    </div>
                </div>
                <div class="col-12">
                    <div class="row">
                        <div class="col-3">
                            <button type="submit" class="btn btn-primary btn-block btn-sm"><i class="fa fa-save"></i> Salva</button>
                        </div>
                        <div class="col-3">
                            <a href="{{route('planets.show', [$planet->id])}}">
                                <button type="button" class="btn btn-danger btn-block btn-sm"><i class="fa fa-backward"></i> Indietro</button>                    
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>
@stop

@section('js')
    <script> 
        var planetRgb = @json($planet->rgb);
        function hexToRgbStr(hex) {
            var r = parseInt(hex.substr(1, 2), 16);
            var g = parseInt(hex.substr(3, 2), 16);
            var b = parseInt(hex.substr(5, 2), 16);
            return r + ',' + g + ',' + b;
        }
        function rgbToHex(rgb) {
            var parts = String(rgb || '').split(',');
            if (parts.length !== 3) return '#ffdd44';
            var h = function (v) { return ('0' + Math.max(0, Math.min(255, parseInt(v, 10) || 0)).toString(16)).slice(-2); };
            return '#' + h(parts[0]) + h(parts[1]) + h(parts[2]);
        }
        $(document).ready(function () {
            if (planetRgb) {
                $('#rgb_picker').val(rgbToHex(planetRgb));
            }
            $('#rgb_picker').on('input', function () {
                var rgb = hexToRgbStr($(this).val());
                $('#rgb').val(rgb);
                $('#rgb_value').text(rgb);
            });
        });
    </script>
@stop