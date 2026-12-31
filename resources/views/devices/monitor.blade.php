@extends('layouts.app')

@section('container-class', 'container-fluid px-4')

@section('content')
@php
    $icons = [
        'online' => 'fa-check-circle text-success',
        'warning' => 'fa-exclamation-circle text-warning',
        'offline' => 'fa-times-circle text-danger',
        'unknown' => 'fa-question-circle text-secondary',
    ];
    $labels = [
        'online' => __('common.online'),
        'warning' => __('devices.monitor_delayed'),
        'offline' => __('common.offline'),
        'unknown' => __('devices.monitor_never'),
    ];
    $limits = ['online' => '< 5 min', 'warning' => '5–15 min', 'offline' => '> 15 min', 'unknown' => ''];
    $number = 0;
@endphp
<style>
    .monitor-board { columns: 21rem; column-gap: .75rem; }
    .monitor-office { break-inside: avoid; margin-bottom: .75rem; border: 1px solid #dee2e6; border-radius: .375rem; overflow: hidden; }
    .monitor-office header { display: flex; gap: .5rem; padding: .25rem .6rem; background: #e9ecef; font-weight: 600; }
    .monitor-device { display: flex; align-items: center; gap: .5rem; padding: .2rem .6rem; border-top: 1px solid #f1f3f5; font-size: .9rem; }
    .monitor-device.warning { background: #fff8e1; }
    .monitor-device.offline { background: #fdecee; }
    .monitor-number { width: 1.4rem; text-align: right; color: #6c757d; }
    .monitor-name { flex: 1; min-width: 0; }
    .monitor-name a { display: block; color: inherit; text-decoration: none; }
    .monitor-name a:hover { text-decoration: underline; }
</style>

<div class="d-flex flex-wrap align-items-center gap-3 mb-2">
    <h4 class="mb-0">{{ __('devices.monitor_title') }}</h4>
    <div class="ms-auto text-muted small">
        <span id="monitor-stale" class="badge bg-danger" hidden>{{ __('devices.monitor_stale') }}</span>
        {{ __('devices.monitor_updated') }} <span id="monitor-updated"></span>
        <button type="button" class="btn btn-sm btn-outline-secondary ms-2" id="monitor-refresh"
                title="{{ __('common.refresh') }}" aria-label="{{ __('common.refresh') }}">
            <i class="fas fa-sync-alt"></i>
        </button>
    </div>
</div>

<div id="monitor">
    <div class="d-flex flex-wrap align-items-center mb-2" style="gap: .25rem 1.25rem">
        @foreach ($labels as $status => $label)
            @if ($status !== 'unknown' || $statuses->get($status))
                <span class="text-nowrap">
                    <i class="fas {{ $icons[$status] }}"></i>
                    <strong>{{ $statuses->get($status, 0) }}</strong> {{ $label }}
                    <small class="text-muted">{{ $limits[$status] }}</small>
                </span>
            @endif
        @endforeach
        <span class="text-nowrap">
            <span class="badge bg-warning text-dark"><i class="fas fa-history"></i></span>
            <strong>{{ $withDesfases }}</strong> {{ __('devices.monitor_with_desfases') }}
        </span>
        <small class="text-muted text-nowrap ms-auto">
            <i class="far fa-clock"></i> {{ __('devices.monitor_office_time') }}
            <i class="fas fa-fingerprint ms-3"></i> {{ __('devices.last_attendance') }}
        </small>
    </div>

    <div class="monitor-board">
        @foreach ($groups as $officeId => $devices)
            @php
                $oficina = $devices->first()->oficina;
                $officeTime = $devices->first()->getCurrentOfficeTime();
            @endphp
            <section class="monitor-office">
                <header>
                    <span class="flex-fill">{{ $oficina->ubicacion ?? __('devices.no_office') }}</span>
                    @if ($officeTime)
                        <span class="text-nowrap" title="{{ __('devices.monitor_office_time') }}"><i class="far fa-clock text-muted"></i> {{ $officeTime->format('H:i') }}</span>
                    @elseif ($oficina)
                        <span class="text-nowrap text-danger small"><i class="fas fa-exclamation-triangle"></i> {{ __('devices.monitor_no_timezone') }}</span>
                    @endif
                </header>
                @foreach ($devices as $device)
                    <div class="monitor-device {{ $device->monitor_status }}">
                        <i class="fas {{ $icons[$device->monitor_status] }}" title="{{ $labels[$device->monitor_status] }}"></i>
                        <span class="monitor-number">{{ ++$number }}</span>
                        <span class="monitor-name">
                            <a href="{{ route('devices.activity', ['id' => $device->id]) }}">{{ $device->name ?: $device->serial_number }}</a>
                            @if ($device->monitor_status === 'unknown')
                                <small class="text-muted">{{ $labels['unknown'] }}</small>
                            @elseif ($device->monitor_status !== 'online')
                                <small class="{{ $device->monitor_status === 'offline' ? 'text-danger' : 'text-muted' }}">{{ __('devices.monitor_last_seen') }} {{ $device->online->diffForHumans() }}</small>
                            @endif
                        </span>
                        @if ($device->discrepancy_count > 0)
                            <a class="badge bg-warning text-dark text-decoration-none" title="{{ __('devices.desfases_hoy') }}"
                               href="{{ route('devices.attendance', array_filter(['oficina_id' => $officeId, 'desfasados' => 'on', 'selectedDate' => ($officeTime ?? now())->toDateString()])) }}">
                                <i class="fas fa-history"></i> {{ $device->discrepancy_count }}
                            </a>
                        @endif
                        <span class="text-nowrap text-muted" title="{{ __('devices.last_attendance') }}">
                            <i class="fas fa-fingerprint"></i> {{ $device->last_attendance_human ?? '—' }}
                        </span>
                    </div>
                @endforeach
            </section>
        @endforeach
    </div>
</div>
@endsection

@section('scripts')
<script>
(function () {
    const updated = document.getElementById('monitor-updated');
    const stale = document.getElementById('monitor-stale');
    const stamp = () => { updated.textContent = new Date().toLocaleTimeString(); };

    // Swapped in place: a full reload would leave the browser's error page on
    // screen, and stop refreshing, if the server is down for a moment.
    async function refresh() {
        try {
            const response = await fetch(window.location.href, { cache: 'no-store' });
            if (!response.ok) throw new Error(response.status);
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const board = page.getElementById('monitor');
            if (!board) {
                window.location.reload(); // signed out: show the login page
                return;
            }
            document.getElementById('monitor').replaceWith(board);
            stale.hidden = true;
            stamp();
        } catch (e) {
            stale.hidden = false;
        }
    }

    stamp();
    document.getElementById('monitor-refresh').addEventListener('click', refresh);
    setInterval(refresh, 30000);
})();
</script>
@endsection
