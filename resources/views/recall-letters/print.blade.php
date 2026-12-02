<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $content->letter->letter_number }}</title>
    <link rel="stylesheet" href="{{ asset('css/recall-letter.css') }}">
</head>
<body class="recall-print">
    <nav class="recall-print-actions" aria-label="Print controls">
        <a href="{{ route('recall-letters.show', $content->letter) }}">Back to letter</a>
        <button type="button" onclick="window.print()">Print letter</button>
    </nav>
    @include('recall-letters.letter')
</body>
</html>
