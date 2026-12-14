{{-- The provider's attribution, and the rule that hides its badge.

     Included by both `<x-laranail-captcha::captcha />` and `<x-laranail-captcha::branding />`
     rather than written twice, because the two must emit byte-identical markup: a layout that
     places the notice itself and a form that renders it inline are the same obligation, and a
     second copy of this file is how one of them ends up carrying last year's wording.

     `$attribution` is a resolved value object, never config. The selector reaching the `<style>`
     element comes from the Provider enum and is never caller-supplied — the one value in this
     package that lands inside executable CSS. --}}

@if ($attribution->badgeCss())
    @once
        <style @if ($nonce ?? null) nonce="{{ $nonce }}" @endif>{{ $attribution->badgeCss() }}</style>
    @endonce
@endif

@if ($attribution->showNotice)
    <p class="{{ $attribution->noticeClass }}">{{ $text }}</p>
@endif
