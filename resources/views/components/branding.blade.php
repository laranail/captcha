{{-- `<x-laranail-captcha::branding />` — the notice on its own, for a layout that wants it in a
     footer rather than beside the field. The shared partial does the work. --}}
@include('laranail/captcha::partials.attribution', [
    'attribution' => $attribution,
    'text'        => $noticeText,
    'nonce'       => $nonce,
])
