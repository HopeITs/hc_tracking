@if ($table['preamble'] !== [])
    <table class="filters" dir="{{ $direction }}">
        @foreach ($table['preamble'] as $line)
            @if ($line !== [''])
                <tr>
                    @foreach ($line as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @endif
        @endforeach
    </table>
@endif
