<html>
    <head>
        <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
        <style type="text/css"></style>
    </head>
    <body>
        <div class="inner-box clearfix">
            <h2>{{ __('home/ajax/info.aj_info_about_title') }}</h2>
            <p>{!! __('home/ajax/info.aj_info_about_description') !!}</p>
        </div>
        <div class="inner-box clearfix">
            <h2>{{ __('home/ajax/info.aj_info_features') }}</h2>
            <ul>
                <li>{!! __('home/ajax/info.aj_info_description_line1') !!}</li>
                <li>{!! __('home/ajax/info.aj_info_description_line2') !!}</li>
                <li>{!! __('home/ajax/info.aj_info_description_line3') !!}</li>
                <li>{!! __('home/ajax/info.aj_info_description_line4') !!}</li>
                <li>{!! __('home/ajax/info.aj_info_description_line5') !!}</li>
                <li>{!! __('home/ajax/info.aj_info_description_line6') !!}</li>
                <li>{!! __('home/ajax/info.aj_info_description_line7') !!}</li>
                <li>{!! __('home/ajax/info.aj_info_description_line8') !!}</li>
            </ul>
        </div>
        <div class="inner-box last clearfix">
            <h2>{{ __('home/ajax/info.aj_info_images') }}</h2>
            <div id="screens">
            </div>
            <br class="clearfloat" />
        </div>
        <script type="text/javascript">
            $(document).ready(function () {
                //GALLERY Fancybox
                $('#screens a').fancybox({
                    'overlayColor': '#000',
                    'hideOnContentClick': true,
                    'onStart': function () {
                        $.validationEngine.closePrompt('.formError', true);
                    }
                });
            });
        </script>
    </body>
</html>