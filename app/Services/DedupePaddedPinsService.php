<?php

namespace App\Services;

use App\Models\Agente;
use App\Models\Command;
use App\Models\Device;
use App\Models\DeviceEmployee;
use App\Models\FacePhoto;
use App\Models\FaceTemplate;
use App\Models\FingerprintTemplate;
use Illuminate\Support\Collection;

/**
 * Removes the zero-padded duplicate users ("0001") that terminals received
 * before agentes.idagente was cast to integer, keeping the plain one ("1").
 *
 * Deleting a user also erases their biometrics on the terminal, so nothing is
 * deleted until the terminal has acknowledged the plain user and a copy of
 * every fingerprint held only under the padded PIN. That takes more than one
 * run: each run looks at the acknowledgements and does the next safe step.
 * There is no confirmed way to write faces to these terminals, so a user whose
 * face exists only under the padded PIN is held for a person to decide.
 *
 * @author XMindware
 */
class DedupePaddedPinsService
{
    public const TYPE_COPY_FP = 'dedupe_fingertmp';
    public const TYPE_DELETE = 'dedupe_delete';

    public const DONE = 'done';
    public const WAITING = 'waiting';
    public const PREPARE = 'prepare';
    public const DELETE = 'delete';
    public const HELD = 'held';

    public function __construct(protected CommandIdService $commandIdService)
    {
    }

    /**
     * @param array<int, string>|null $only plain PINs to limit the run to
     * @return Collection<int, array{pin: string, keep: string, action: string, detail: string}>
     */
    public function forDevice(
        Device $device,
        bool $apply = false,
        ?array $only = null,
        bool $dropFaces = false,
        bool $includeUnknown = false
    ): Collection {
        $userCommands = $this->userCommands($device);

        $prints = FingerprintTemplate::where('sn', $device->serial_number)->valid()
            ->get(['id', 'pin', 'fid', 'captured_at'])->groupBy(fn ($t) => 'p' . $t->pin);
        $faces = FaceTemplate::where('sn', $device->serial_number)->valid()->get(['pin', 'captured_at'])
            ->concat(FacePhoto::where('sn', $device->serial_number)->get(['pin', 'captured_at']))
            ->groupBy(fn ($t) => 'p' . $t->pin);

        // Users the terminal itself reported holding.
        $received = DeviceEmployee::where('sn', $device->serial_number)->get(['pin', 'last_received_at'])
            ->keyBy(fn ($e) => 'p' . $e->pin);

        // Collection keys are prefixed because PHP turns "1" into an int key.
        return $userCommands->keys()->concat($prints->keys())->concat($faces->keys())->concat($received->keys())
            ->map(fn ($key) => substr($key, 1))
            ->uniqueStrict() // loosely, "0001" == "1"
            ->filter(fn (string $pin) => preg_match('/^0+[1-9]\d*$/', $pin) === 1)
            ->filter(fn (string $pin) => $only === null || in_array(ltrim($pin, '0'), $only, true))
            ->sort()
            ->map(function (string $pin) use (
                $device, $apply, $dropFaces, $includeUnknown, $userCommands, $prints, $faces, $received
            ) {
                $keep = ltrim($pin, '0');
                $none = collect();

                [$action, $detail] = $this->step(
                    $device,
                    $pin,
                    $keep,
                    $apply,
                    $dropFaces,
                    $includeUnknown,
                    $userCommands->get("p$pin", $none),
                    $userCommands->get("p$keep", $none),
                    $prints->get("p$pin", $none),
                    $prints->get("p$keep", $none),
                    $faces->get("p$pin", $none),
                    $faces->get("p$keep", $none),
                    $received->get("p$pin"),
                    $received->get("p$keep")
                );

                return compact('pin', 'keep', 'action', 'detail');
            })
            ->values();
    }

    /**
     * @return array{0: string, 1: string} action, detail
     */
    protected function step(
        Device $device,
        string $pin,
        string $keep,
        bool $apply,
        bool $dropFaces,
        bool $includeUnknown,
        Collection $paddedCommands,
        Collection $plainCommands,
        Collection $paddedPrints,
        Collection $plainPrints,
        Collection $paddedFaces,
        Collection $plainFaces,
        ?DeviceEmployee $paddedReceived,
        ?DeviceEmployee $plainReceived
    ): array {
        // An unsent upload of the padded PIN would recreate the duplicate.
        $unsent = $paddedCommands->filter(fn ($c) => $c->verb === 'UPDATE' && $c->executed_at === null);
        if ($apply && $unsent->isNotEmpty()) {
            Command::whereKey($unsent->pluck('id'))->whereNull('executed_at')->update([
                'executed_at' => now(),
                'failed_at' => now(),
                'response' => 'Cancelled: zero-padded PIN',
            ]);
        }

        $last = $paddedCommands->reject(fn ($c) => $unsent->contains($c))->last();

        if ($last !== null && $last->verb === 'DELETE') {
            if ($last->completed_at !== null) {
                $seenAgain = $paddedPrints->concat($paddedFaces)
                    ->contains(fn ($t) => $t->captured_at !== null && $t->captured_at->gt($last->completed_at))
                    || $paddedReceived?->last_received_at?->gt($last->completed_at);

                if (!$seenAgain) {
                    if ($apply) {
                        $this->relabelPrints($paddedPrints, $plainPrints, $keep);
                    }

                    return [self::DONE, 'terminal confirmed the delete'];
                }
            } elseif ($last->failed_at === null) {
                return [self::WAITING, 'delete queued, not confirmed yet'];
            }
        }

        $agentes = Agente::withTrashed()
            ->where('idempresa', $device->idempresa)
            ->where('idoficina', $device->idoficina)
            ->where('idagente', $keep)
            ->get();

        if ($agentes->isEmpty()) {
            return [self::HELD, "no employee $keep in this office"];
        }

        $agente = $agentes->first(fn (Agente $a) => !$a->trashed());

        if ($agente === null) {
            return $this->delete($device, $pin, $apply, 'employee was removed from the office');
        }

        // If the terminal has since listed the padded user but never the plain
        // one, anything recorded earlier for the plain PIN proves nothing.
        $listedAt = $plainReceived === null ? $paddedReceived?->last_received_at : null;
        $outdated = fn ($at) => $listedAt !== null && $at !== null && $listedAt->gt($at);
        $plainPrints = $plainPrints->reject(fn ($t) => $outdated($t->captured_at));
        $plainFaces = $plainFaces->reject(fn ($t) => $outdated($t->captured_at));

        if ($paddedFaces->isNotEmpty() && $plainFaces->isEmpty() && !$dropFaces) {
            return [self::HELD, "face enrolled only under $pin; enrol it under $keep, or use --drop-faces"];
        }

        $noEnrolment = $paddedPrints->isEmpty() && $plainPrints->isEmpty()
            && $paddedFaces->isEmpty() && $plainFaces->isEmpty();

        if ($noEnrolment && !$includeUnknown) {
            return [self::HELD, 'server has no enrolment for either PIN; pull first, or use --include-unknown'];
        }

        $queued = [];
        $waiting = [];

        $plain = $plainCommands->last();
        if ($plain === null || $plain->verb !== 'UPDATE' || $plain->failed_at !== null
            || $outdated($plain->completed_at)) {
            $queued[] = "user $keep";
            if ($apply && $device->populate(collect([$agente])) !== 1) {
                return [self::HELD, "could not queue user $keep"];
            }
        } elseif ($plain->completed_at === null) {
            // Uploads sent before acknowledgements were recorded never get one.
            if ($plain->executed_at !== null && $plain->executed_at->lt(now()->subHour())) {
                $queued[] = "user $keep";
                if ($apply && $device->populate(collect([$agente])) !== 1) {
                    return [self::HELD, "could not queue user $keep"];
                }
            } else {
                $waiting[] = "user $keep";
            }
        }

        foreach ($paddedPrints->whereNotIn('fid', $plainPrints->pluck('fid')->all()) as $print) {
            $copy = $device->commands()
                ->where('type', self::TYPE_COPY_FP)
                ->where('reference', "PIN:$keep/FID:{$print->fid}")
                ->orderByDesc('id')
                ->first();

            if ($copy !== null && $copy->completed_at !== null && !$outdated($copy->completed_at)) {
                continue;
            }

            if ($copy !== null && $copy->completed_at === null && $copy->failed_at === null) {
                $waiting[] = "finger {$print->fid}";
                continue;
            }

            $queued[] = "finger {$print->fid}" . ($copy?->failed_at !== null ? ' (refused before)' : '');
            if ($apply) {
                $this->copyPrint($device, $print->id, $keep);
            }
        }

        if ($queued !== []) {
            return [self::PREPARE, 'send ' . implode(', ', $queued) . " to $keep before deleting"];
        }

        if ($waiting !== []) {
            return [self::WAITING, implode(', ', $waiting) . ' not confirmed yet'];
        }

        return $this->delete($device, $pin, $apply, "$keep is confirmed on the terminal");
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function delete(Device $device, string $pin, bool $apply, string $why): array
    {
        if ($apply) {
            $cmdId = $this->commandIdService->getNextCmdId();
            $device->commands()->create([
                'command' => $cmdId,
                'type' => self::TYPE_DELETE,
                'reference' => "PIN:$pin",
                'data' => "C:{$cmdId}:DATA DELETE USERINFO PIN={$pin}",
            ]);
        }

        return [self::DELETE, $why];
    }

    protected function copyPrint(Device $device, int $templateId, string $keep): void
    {
        $print = FingerprintTemplate::findOrFail($templateId);
        $cmdId = $this->commandIdService->getNextCmdId();

        $device->commands()->create([
            'command' => $cmdId,
            'type' => self::TYPE_COPY_FP,
            'reference' => "PIN:$keep/FID:{$print->fid}",
            'data' => sprintf(
                "C:%d:DATA UPDATE FINGERTMP PIN=%s\tFID=%d\tSize=%d\tValid=%d\tTMP=%s",
                $cmdId,
                $keep,
                $print->fid,
                $print->size ?: strlen($print->template),
                $print->valid,
                $print->template
            ),
        ]);
    }

    /**
     * The terminal now holds these fingers under the plain PIN; make our
     * records say so. A finger already on record there is left untouched.
     */
    protected function relabelPrints(Collection $padded, Collection $plain, string $keep): void
    {
        $padded->whereNotIn('fid', $plain->pluck('fid')->all())
            ->each(fn (FingerprintTemplate $t) => $t->forceFill(['pin' => $keep])->save());
    }

    /**
     * Every user upload/delete queued for this terminal, oldest first, grouped
     * by the exact PIN text.
     */
    protected function userCommands(Device $device): Collection
    {
        return $device->commands()
            ->where('data', 'like', '%USERINFO PIN=%')
            ->orderBy('id')
            ->get(['id', 'data', 'executed_at', 'completed_at', 'failed_at'])
            ->filter(function (Command $c) {
                if (!preg_match('/DATA (UPDATE|DELETE) USERINFO PIN=(\d+)/', $c->data, $m)) {
                    return false;
                }
                $c->verb = $m[1];
                $c->pin = $m[2];

                return true;
            })
            ->groupBy(fn (Command $c) => 'p' . $c->pin);
    }
}
