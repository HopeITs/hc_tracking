@if (($table['beneficiaries'] ?? null) !== null)
    <h3 dir="{{ $direction }}">{{ $table['beneficiaries']['title'] }}</h3>
    <table dir="{{ $direction }}">
        <thead>
            <tr>
                @foreach ($table['beneficiaries']['headings'] as $heading)
                    <th>{{ $heading }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($table['beneficiaries']['rows'] as $row)
                <tr>
                    @foreach ($row as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
