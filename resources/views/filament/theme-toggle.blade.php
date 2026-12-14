{{-- Light / dark switch in the top bar, between the bell and the account menu (it used to sit inside the account menu). --}}
<button
    type="button"
    class="farah-theme-toggle"
    x-data="{ dark: document.documentElement.classList.contains('dark') }"
    x-on:click="
        dark = ! dark
        localStorage.setItem('filament:theme:mode', dark ? 'dark' : 'light')
        document.documentElement.classList.toggle('dark', dark)
        $dispatch('theme-changed', dark ? 'dark' : 'light')
    "
    x-bind:aria-label="dark ? @js(__('admin.theme_light')) : @js(__('admin.theme_dark'))"
    x-bind:title="dark ? @js(__('admin.theme_light')) : @js(__('admin.theme_dark'))"
>
    <span x-show="! dark">@svg('heroicon-o-moon', ['width' => 22, 'height' => 22])</span>
    <span x-show="dark" x-cloak>@svg('heroicon-o-sun', ['width' => 22, 'height' => 22])</span>
</button>
