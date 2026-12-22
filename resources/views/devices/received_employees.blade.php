@extends('layouts.app')

@section('content')
    <div class="container">
        <h2>{{ __('devices.received_title') }}</h2>
        <p class="text-muted">{{ __('devices.received_help') }}</p>

        <form method="get" class="row g-2 align-items-end mb-3">
            <div class="col-auto">
                <label for="device_id" class="form-label">{{ __('devices.device') }}</label>
                <select name="device_id" id="device_id" class="form-control" onchange="this.form.submit()">
                    <option value="">{{ __('devices.all_devices') }}</option>
                    @foreach ($devices as $d)
                        <option value="{{ $d->id }}" @selected($device?->id === $d->id)>
                            {{ $d->name ?: $d->serial_number }}{{ $d->oficina ? ' - ' . $d->oficina->ubicacion : '' }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto">
                <noscript><button type="submit" class="btn btn-primary">{{ __('devices.filter') }}</button></noscript>
                @if ($device)
                    <a href="{{ route('devices.pullFingerprints', ['id' => $device->id]) }}" class="btn btn-success">
                        {{ __('devices.request_employees') }}
                    </a>
                @endif
            </div>
        </form>

        @if (!$device)
            <div class="table-responsive">
                <table class="table table-bordered">
                    <thead>
                        <tr>
                            <th>{{ __('devices.device') }}</th>
                            <th>{{ __('devices.oficina') }}</th>
                            <th>{{ __('devices.received') }}</th>
                            <th>{{ __('devices.duplicates') }}</th>
                            <th>{{ __('devices.last_received') }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($devices as $d)
                            @php
                                $rows = $received->get($d->serial_number, collect());
                                $duplicates = $rows->filter->isPadded()->count();
                            @endphp
                            <tr>
                                <td>{{ $d->name ?: $d->serial_number }}</td>
                                <td>{{ $d->oficina?->ubicacion }}</td>
                                <td>{{ $rows->count() }}</td>
                                <td>
                                    @if ($duplicates)
                                        <span class="badge bg-danger">{{ $duplicates }}</span>
                                    @else
                                        0
                                    @endif
                                </td>
                                <td>{{ $rows->max('last_received_at')?->format('Y-m-d H:i') ?? __('devices.never') }}</td>
                                <td><a href="{{ route('devices.receivedEmployees', ['device_id' => $d->id]) }}">{{ __('devices.view_list') }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p>
                <strong>{{ __('devices.received') }}: {{ $employees->count() }}</strong>
                &middot; {{ __('devices.status_ok') }}: {{ $counts->get('ok', 0) }}
                &middot; {{ __('devices.duplicates') }}: {{ $counts->get('padded', 0) }}
                &middot; {{ __('devices.status_unknown') }}: {{ $counts->get('unknown', 0) }}
            </p>

            <div class="table-responsive">
                <table class="table table-bordered">
                    <thead>
                        <tr>
                            <th>{{ __('devices.employee_pin') }}</th>
                            <th>{{ __('devices.employee_name') }}</th>
                            <th>{{ __('devices.status') }}</th>
                            <th>{{ __('devices.fingers') }}</th>
                            <th>{{ __('devices.face') }}</th>
                            <th>{{ __('devices.last_received') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($employees as $e)
                            <tr>
                                <td>{{ $e->pin }}</td>
                                <td>
                                    {{ $e->name }}
                                    @if ($e->privilege)
                                        <span class="badge bg-info">{{ __('devices.privilege_admin') }}</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($e->status === 'ok')
                                        <span class="badge bg-success">{{ __('devices.status_ok') }}</span>
                                    @elseif ($e->status === 'padded')
                                        <span class="badge bg-danger">{{ __('devices.status_padded', ['pin' => $e->plainPin()]) }}</span>
                                    @else
                                        <span class="badge bg-warning text-dark">{{ __('devices.status_unknown') }}</span>
                                    @endif
                                </td>
                                <td>{{ $e->fingers ?: '-' }}</td>
                                <td>{{ $e->hasFace ? __('devices.on_file') : '-' }}</td>
                                <td>{{ $e->last_received_at?->format('Y-m-d H:i') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center text-muted py-4">{{ __('devices.none_received') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <h4 class="mt-4">{{ __('devices.missing_title') }} ({{ $missing->count() }})</h4>
            @if ($missing->isEmpty())
                <p class="text-muted">{{ __('devices.none_missing') }}</p>
            @else
                <div class="table-responsive">
                    <table class="table table-bordered">
                        <thead>
                            <tr>
                                <th>{{ __('devices.employee_pin') }}</th>
                                <th>{{ __('devices.employee_name') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($missing as $a)
                                <tr>
                                    <td>{{ $a->idagente }}</td>
                                    <td>{{ $a->fullname }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </div>
@endsection
