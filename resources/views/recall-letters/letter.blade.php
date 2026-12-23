<article class="recall-letter" aria-label="Recall letter" data-table-output-ignore data-table-pagination-ignore>
    <div class="recall-reference"><p>{{ $content->letter->letter_number }}</p><p>{{ $content->date }}</p></div>
    <div class="recall-address"><strong>{{ $content->recipient }}</strong>
        @if (filled($content->letter->agency_address))<p class="recall-lines">{{ $content->letter->agency_address }}</p>@endif
        <p>{{ $content->agreement }}</p>
    </div>
    <div class="recall-subject"><p>{{ $content::SUBJECT }}</p><p>{{ $content::REFERENCE }}</p></div>
    <p class="recall-prose">{{ $content::INTRO }}</p>
    <table aria-label="Employees recalled">
        <colgroup>@foreach ($content::COLUMN_PERCENT as $width)<col class="recall-col-{{ $width }}">@endforeach</colgroup>
        <thead><tr>@foreach ($content::HEADINGS as $heading)<th scope="col">{{ $heading }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach ($content->rows() as $row)
                <tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
            @endforeach
        </tbody>
    </table>
    <p class="recall-prose">{{ $content::CLOSING }}</p>
    <p>{{ $content::REPORT }}</p>
    <p class="recall-signature">{{ $content::SIGNATORY }}</p>
    @if (filled($content->letter->copy_to))
        <div class="recall-copy"><strong>Copy to</strong><p class="recall-lines">{{ $content->letter->copy_to }}</p></div>
    @endif
</article>
