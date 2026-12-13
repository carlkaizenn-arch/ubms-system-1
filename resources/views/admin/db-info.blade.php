@extends('layouts.app')

@section('title', 'Database connection info')

@section('content')
    <section class="page-heading">
        <div>
            <p class="eyebrow">ADMINISTRATION</p>
            <h1>Database connection info</h1>
            <p>Read-only details about the active database connection. Credentials are not displayed.</p>
        </div>
    </section>

    <section class="panel">
        <table>
            <tbody>
                @foreach ($databaseInfo as $label => $value)
                    <tr>
                        <th scope="row">{{ $label }}</th>
                        <td>{{ $value }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
@endsection
