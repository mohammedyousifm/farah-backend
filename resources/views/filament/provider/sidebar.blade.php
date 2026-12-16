@php($menuStore && filament()->setTenant($menuStore, isQuiet: true))
@include('filament-panels::livewire.sidebar')
@php($menuStore && filament()->setTenant(null, isQuiet: true))
