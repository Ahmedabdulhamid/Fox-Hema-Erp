<style data-fox-appearance>
    :root { @foreach($light as $name => $value) {{ $name }}: {{ $value }}; @endforeach }
    html.dark { @foreach($dark as $name => $value) {{ $name }}: {{ $value }}; @endforeach }
    [data-pos-terminal] { @foreach($posLight as $name => $value) {{ $name }}: {{ $value }}; @endforeach }
    html.dark [data-pos-terminal] { @foreach($posDark as $name => $value) {{ $name }}: {{ $value }}; @endforeach }
    .fi-simple-layout {
        background-color: {{ $loginBackgroundColor }};
        @if($loginBackgroundUrl !== null)
            background-image: linear-gradient(rgb(6 18 34 / 46%), rgb(6 18 34 / 46%)), url({{ Illuminate\Support\Js::from($loginBackgroundUrl) }});
            background-position: center;
            background-size: cover;
        @endif
    }
    .fi-simple-main { @if($loginCardColor) background-color: {{ $loginCardColor }}; @endif }
    .fi-simple-layout {
        @if($loginPrimaryColor) --fox-primary: {{ $loginPrimaryColor }}; --fox-action: {{ $loginPrimaryColor }}; @endif
        @if($loginPrimaryHoverColor) --fox-primary-hover: {{ $loginPrimaryHoverColor }}; @endif
        @if($loginInputBorderColor) --fox-input-border: {{ $loginInputBorderColor }}; @endif
        @if($loginInputFocusColor) --fox-input-focus: {{ $loginInputFocusColor }}; @endif
    }
</style>
