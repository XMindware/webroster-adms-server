@extends('layouts.app')

@section('content')
    <style>
        #devices tbody { border-top: 0; }
        #devices:not(.grouped) .group-row,
        #devices.grouped .office-col,
        #devices.grouped tbody.collapsed .device-row { display: none; }
        #devices .group-btn { width: 100%; padding: 0; border: 0; background: none; font-weight: inherit; text-align: left; }
        #devices .collapsed .group-btn .fa-chevron-down { transform: rotate(-90deg); }
    </style>
    <div class="container">
        <h2>{{ $title }}</h2>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <a href="{{ route('devices.create') }}" class="btn btn-primary">{{ __('devices.create_device') }}</a>
            <a href="{{ route('devices.monitor') }}" class="btn btn-success">
                <i class="fas fa-traffic-light"></i> {{ __('devices.monitor_status') }}
            </a>
            <div class="form-check form-switch ms-auto mb-0">
                <input class="form-check-input" type="checkbox" role="switch" id="group-toggle">
                <label class="form-check-label" for="group-toggle">{{ __('devices.group_by_office') }}</label>
            </div>
        </div>
        <!-- success message -->
        @if(session('success'))
            <div class="alert alert-success">
                {{ session('success') }}
            </div>
        @endif
        <!-- error message -->
        @if(session('error'))
            <div class="alert alert-danger">
                {{ session('error') }}
            </div>
        @endif
        <div class="table-responsive mb-3">
        <table class="table table-hover align-middle mb-0" id="devices">
            <thead class="table-light">
                <tr>
                    <th class="text-end">#</th>
                    <th>{{ __('devices.id') }}</th>
                    <th class="office-col">{{ __('devices.oficina') }}</th>
                    <th>{{ __('devices.ubicacion') }}</th>
                    <th>{{ __('common.online') }}</th>
                    <th>{{ __('devices.last_attendance') }}</th>
                    <th class="text-center">{{ __('devices.desfases_hoy') }}</th>
                    <th>{{ __('common.actions') }}</th>
                </tr>
            </thead>
            @php $number = 0; @endphp
            @foreach ($groups as $officeId => $devices)
                @php
                    $officeName = $devices->first()->oficina->ubicacion ?? __('devices.no_office');
                    $offline = $devices->filter(fn ($d) => !$d->online || $d->online->diffInMinutes(now()) > 5)->count();
                @endphp
                <tbody data-office="{{ $officeId }}">
                    <tr class="group-row table-secondary">
                        <th colspan="8" scope="rowgroup">
                            <button type="button" class="group-btn" aria-expanded="true">
                                <i class="fas fa-chevron-down me-2"></i>{{ $officeName }}
                                <span class="badge bg-secondary ms-2">{{ $devices->count() }}</span>
                                @if ($offline > 0)
                                    <span class="badge bg-danger ms-1">{{ $offline }} {{ __('devices.offline_warning') }}</span>
                                @endif
                            </button>
                        </th>
                    </tr>
                    @foreach ($devices as $d)
                        @php
                            $lastAttendance = $d->getLastAttendance();
                            $minutes = $d->online ? $d->online->diffInMinutes(now()) : null;
                        @endphp
                        <tr class="device-row">
                            <td class="text-end text-muted">{{ ++$number }}</td>
                            <td>{{ $d->idreloj }}</td>
                            <td class="office-col">{{ $d->oficina->ubicacion ?? '' }}</td>
                            <td class="fw-bold">{{ $d->name }}</td>
                            <td class="text-nowrap">
                                @if ($minutes === null)
                                    <span class="text-muted"><i class="fas fa-question-circle"></i> {{ __('common.unknown') }}</span>
                                @elseif ($minutes < 1)
                                    <i class="fas fa-check-circle text-success"></i> {{ __('common.online') }}
                                @else
                                    <i class="fas {{ $minutes <= 5 ? 'fa-exclamation-circle text-warning' : 'fa-times-circle text-danger' }}"></i>
                                    {{ $d->online->diffForHumans() }}
                                @endif
                            </td>
                            <td class="text-nowrap">{{ $lastAttendance ? $lastAttendance->created_at->diffForHumans() : __('common.unknown') }}</td>
                            <td class="text-center">
                                @if ($d->hayDesfasesHoy())
                                    <i class="fas fa-times-circle text-danger" title="{{ __('common.yes') }}"></i>
                                @else
                                    <i class="fas fa-check-circle text-success" title="{{ __('common.no') }}"></i>
                                @endif
                            </td>
                            <td>
                                <div class="d-flex flex-nowrap gap-1 text-nowrap">
                                    <a href="{{ route('devices.populate', ['id' => $d->id ]) }}" class="btn btn-sm btn-outline-primary">{{ __('navigation.employees') }}</a>
                                    <a href="{{ route('devices.edit', ['id' => $d->id ]) }}" class="btn btn-sm btn-outline-primary">{{ __('common.edit') }}</a>
                                    <a href="{{ route('devices.restart', ['id' => $d->id ]) }}" class="btn btn-sm btn-outline-danger restart-btn">{{ __('devices.restart') }}</a>
                                    <a href="{{ route('devices.pullFingerprints', ['id' => $d->id ]) }}" class="btn btn-sm btn-outline-secondary"
                                       title="{{ __('devices.pull_fingerprints') }}" aria-label="{{ __('devices.pull_fingerprints') }}">
                                        <i class="fas fa-fingerprint"></i>
                                    </a>
                                    <form method="post" action="{{ route('devices.pushFingerprints', ['id' => $d->id ]) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-secondary push-fp-btn"
                                                title="{{ __('devices.push_fingerprints') }}" aria-label="{{ __('devices.push_fingerprints') }}">
                                            <i class="fas fa-share"></i>
                                        </button>
                                    </form>
                                    <a href="{{ route('devices.activity', ['id' => $d->id ]) }}" class="btn btn-sm btn-outline-secondary"
                                       title="{{ __('devices.activity_title') }}" aria-label="{{ __('devices.activity_title') }}">
                                        <i class="fas fa-chart-line"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            @endforeach
        </table>
        </div>
    </div>

    <!-- Confirm Modal -->
    <div class="modal fade" id="confirmModal" tabindex="-1" role="dialog" aria-labelledby="confirmModalLabel" aria-hidden="true">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="confirmModalLabel">{{ __('common.confirm_action') }}</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    {{ __('devices.restart_confirm') }}
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" id="cancelModal" data-dismiss="modal">{{ __('common.cancel') }}</button>
                    <button type="button" class="btn btn-primary" id="confirmBtn">{{ __('common.confirm') }}</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('scripts')
    <script>
        // Kept in localStorage because the page reloads itself every 25 seconds.
        (function () {
            const table = document.getElementById('devices');
            const toggle = document.getElementById('group-toggle');
            const bodies = Array.from(table.querySelectorAll('tbody[data-office]'));
            const store = {
                get(key) { try { return localStorage.getItem(key); } catch (e) { return null; } },
                set(key, value) { try { localStorage.setItem(key, value); } catch (e) {} },
            };

            function setCollapsed(body, collapsed) {
                body.classList.toggle('collapsed', collapsed);
                body.querySelector('.group-btn').setAttribute('aria-expanded', String(!collapsed));
            }

            toggle.checked = store.get('devices.grouped') === '1';
            table.classList.toggle('grouped', toggle.checked);
            const closed = (store.get('devices.collapsed') || '').split(',');
            bodies.forEach(body => setCollapsed(body, closed.includes(body.dataset.office)));

            toggle.addEventListener('change', function () {
                table.classList.toggle('grouped', toggle.checked);
                store.set('devices.grouped', toggle.checked ? '1' : '0');
            });

            bodies.forEach(body => body.querySelector('.group-btn').addEventListener('click', function () {
                setCollapsed(body, !body.classList.contains('collapsed'));
                store.set('devices.collapsed', bodies.filter(b => b.classList.contains('collapsed'))
                    .map(b => b.dataset.office).join(','));
            }));
        })();

        document.addEventListener('DOMContentLoaded', function () {
            let targetUrl = '';

            document.querySelectorAll('.restart-btn').forEach(function (button) {
                button.addEventListener('click', function (event) {
                    event.preventDefault();
                    targetUrl = this.href;
                    $('#confirmModal').modal('show');
                });
            });

            document.getElementById('confirmBtn').addEventListener('click', function () {
                window.location.href = targetUrl;
            });

            document.getElementById('cancelModal').addEventListener('click', function () {
                $('#confirmModal').modal('hide');
            });

            // refresh data-table every 25 seconds
            setInterval(function () {
                window.location.reload();
            }, 25000);
        });
    </script>
@endsection
