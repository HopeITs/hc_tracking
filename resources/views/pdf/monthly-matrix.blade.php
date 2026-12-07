<!doctype html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <title>{{ $table['name'] }}</title>
    <style>
        @include('pdf.matrix.styles')
    </style>
</head>
<body>
    @include('pdf.matrix.preamble')
    @include('pdf.matrix.table', ['rows' => $table['rows']])
    @include('pdf.matrix.beneficiaries')
</body>
</html>
