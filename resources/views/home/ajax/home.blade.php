
<html>
    <head>
        <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
        <style type="text/css"></style>
    </head>
    <body>
        <div class="inner-box clearfix">
            <h2>{{ __('home/ajax/home.aj_home_conquer_universe') }}</h2>
            <p>{!! __('home/ajax/home.aj_home_description') !!}</p>
            @if (in_array('terms', app(\App\Services\Legal\LegalPages::class)->written(), true))
            <a class="button" href="{{ route('legal.show', ['page' => 'terms', 'lang' => app()->getLocale()]) }}" target="_blank" title="{{ __('home/ajax/home.aj_home_rules') }}">
                {{ __('home/ajax/home.aj_home_rules') }}
            </a>
            @endif
        </div>

    <div id="trailer" class="inner-box last clearfix">
        <h2 id="trailer">{{ __('home/ajax/home.aj_home_trailer') }}</h2>
        <div id="flashTrailer">
            <video width="425" height="270" controls autoplay muted poster="{{ asset('assets/video/trailer_play.png') }}" style="background-color: #000">
                <source src="{{ asset('assets/video/trailer.mp4') }}" type="video/mp4">
                <img src="{{ asset('assets/video/trailer_play.png') }}">
            </video>
        </div>
    </div>

    <script type="text/javascript">
        // Trailer-Klick-Error-Ausblendung.
        $('#trailer').click(function () {
            $.validationEngine.closePrompt('.formError', true);
        });
    </script>
    </body>
</html>