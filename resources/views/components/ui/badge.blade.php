@props([
    'color' => 'secondary',
    'variant' => null,
])

@php
    $resolvedColor = $variant ?? $color;
    $colorMap = [
        'primary' => 'bg-primary/15 text-primary border-0',
        'saffron' => 'bg-primary/15 text-primary border-0',
        'default' => 'bg-primary/15 text-primary border-0',
        'orange' => 'bg-orange-500/15 text-orange-700 dark:text-orange-400 border-0',
        'success' => 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400 border-0',
        'emerald' => 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400 border-0',
        'warning' => 'bg-amber-500/15 text-amber-700 dark:text-amber-400 border-0',
        'amber' => 'bg-amber-500/15 text-amber-700 dark:text-amber-400 border-0',
        'danger' => 'bg-rose-500/15 text-rose-700 dark:text-rose-400 border-0',
        'destructive' => 'bg-rose-500/15 text-rose-700 dark:text-rose-400 border-0',
        'rose' => 'bg-rose-500/15 text-rose-700 dark:text-rose-400 border-0',
        'info' => 'bg-cyan-500/15 text-cyan-700 dark:text-cyan-400 border-0',
        'cyan' => 'bg-cyan-500/15 text-cyan-700 dark:text-cyan-400 border-0',
        'blue' => 'bg-blue-500/15 text-blue-700 dark:text-blue-400 border-0',
        'violet' => 'bg-violet-500/15 text-violet-700 dark:text-violet-400 border-0',
        'purple' => 'bg-purple-500/15 text-purple-700 dark:text-purple-400 border-0',
        'secondary' => 'bg-secondary text-muted-foreground border-0',
        'outline' => 'text-muted-foreground border border-border',
    ];
    $colorClass = $colorMap[$resolvedColor] ?? $colorMap['secondary'];
@endphp

<span
    {{ $attributes->merge(['class' => 'inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-medium '.$colorClass]) }}
>{{ $slot }}</span>
