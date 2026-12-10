@props(['items' => []])

@if ($items)
    <nav {{ $attributes->class(['min-w-0'])->merge(['aria-label' => 'Breadcrumb']) }}>
        <ol class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs sm:text-sm">
            @foreach ($items as $item)
                <li class="flex min-w-0 items-center gap-2">
                    @unless ($loop->first)
                        <svg class="h-4 w-4 shrink-0 text-gray-400 dark:text-gray-500" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.21 4.23a.75.75 0 0 1 1.06-.02l5.25 5a.75.75 0 0 1 0 1.08l-5.25 5a.75.75 0 1 1-1.04-1.08L11.91 10l-4.68-4.71a.75.75 0 0 1-.02-1.06Z" clip-rule="evenodd" /></svg>
                    @endunless
                    @if ($loop->last)
                        <span aria-current="page" class="min-w-0 break-words font-semibold text-gray-900 dark:text-gray-100">{{ $item['label'] }}</span>
                    @else
                        <a href="{{ $item['url'] }}" class="min-w-0 break-words rounded font-medium text-gray-500 transition hover:text-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:text-gray-400 dark:hover:text-emerald-300">{{ $item['label'] }}</a>
                    @endif
                </li>
            @endforeach
        </ol>
    </nav>
@endif
