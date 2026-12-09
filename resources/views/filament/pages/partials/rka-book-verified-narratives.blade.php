@php $verifiedNarratives = \App\Services\RkaPlatform\VerifiedBookNarratives::report($automaticSource ?? []); @endphp
@if($verifiedNarratives)
    <details wire:ignore.self class="mt-3 rounded-lg border p-3 dark:border-gray-600">
        <summary class="cursor-pointer text-sm font-medium">Narasi unit terverifikasi ({{ $verifiedNarratives['counts']['included'] }})</summary>
        <p class="mt-2 text-xs text-gray-500">{{ $verifiedNarratives['notice'] }}</p>
        <div class="mt-2 max-h-96 overflow-auto space-y-3" tabindex="0" aria-label="Narasi terverifikasi">
            @foreach($verifiedNarratives['rows'] as $narrative)
                <article class="border-t pt-2 dark:border-gray-600">
                    <h4 class="font-medium text-sm">{{ $narrative['unit'] }}</h4>
                    <p class="text-xs text-gray-500 break-words">{{ \App\Services\RkaPlatform\VerifiedBookNarratives::source($narrative) }}</p>
                    <p class="mt-1 text-xs whitespace-pre-wrap break-words">{{ $narrative['prompt'] }}</p>
                    <p class="mt-2 text-sm whitespace-pre-wrap break-words">{{ $narrative['content'] }}</p>
                </article>
            @endforeach
        </div>
    </details>
@endif
