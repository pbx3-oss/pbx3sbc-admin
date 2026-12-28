<?php

namespace App\Http\Controllers;

use App\Models\Dispatcher;
use App\Models\Domain;
use App\Models\DrGateway;
use App\Models\DrRule;
use App\Services\FleetDidProjector;
use App\Services\FleetDomainOwnership;
use App\Services\OpenSIPSMIService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SbcFleetAdapter HTTP surface for the fleet gatekeeper (S8.10 §2.4).
 */
class FleetSbcController extends Controller
{
    public function health(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'service' => 'pbx3sbc-admin',
        ]);
    }

    /**
     * Read-only projection for catalog reconcile (S10.4).
     * Intent: listTenantDomains — domain name → dispatcher setid.
     */
    public function listDomains(): JsonResponse
    {
        $domains = Domain::query()
            ->orderBy('domain')
            ->get(['domain', 'setid', 'attrs'])
            ->map(static function (Domain $d): array {
                $label = FleetDomainOwnership::labelFromAttrs($d->attrs);

                return [
                    'domain' => (string) $d->domain,
                    'setid' => (int) $d->setid,
                    'fleet_owned' => FleetDomainOwnership::isFleetOwned($d->attrs),
                    'label' => $label,
                    'serving_country' => (DrGateway::parseAttrs($d->attrs)['country'] ?? '') ?: null,
                    'tenant_shortuid' => (DrGateway::parseAttrs($d->attrs)['tenant'] ?? '') ?: null,
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'ok' => true,
            'domains' => $domains,
        ]);
    }

    /**
     * Live dispatcher setids (sets with ≥1 destination) — catalog setid must be one of these.
     * Includes projected Name (description) for Domain Routes / reconcile label checks.
     */
    public function listDispatcherSets(): JsonResponse
    {
        $rows = Dispatcher::query()
            ->orderBy('setid')
            ->orderBy('id')
            ->get(['setid', 'description', 'attrs']);

        $bySet = [];
        foreach ($rows as $row) {
            $setid = (int) $row->setid;
            if ($setid < 1) {
                continue;
            }
            if (! isset($bySet[$setid])) {
                $parsed = DrGateway::parseAttrs($row->attrs);
                $bySet[$setid] = [
                    'setid' => $setid,
                    'destinations' => 0,
                    'description' => trim((string) ($row->description ?? '')),
                    'instance' => isset($parsed['instance']) ? (string) $parsed['instance'] : null,
                ];
            }
            $bySet[$setid]['destinations']++;
            // Prefer a non-empty description if the first row was blank.
            if ($bySet[$setid]['description'] === '') {
                $bySet[$setid]['description'] = trim((string) ($row->description ?? ''));
            }
        }

        $sets = array_values($bySet);
        usort($sets, static fn (array $a, array $b): int => $a['setid'] <=> $b['setid']);

        return response()->json([
            'ok' => true,
            'sets' => $sets,
        ]);
    }

    public function preflight(Request $request): JsonResponse
    {
        $domainName = (string) $request->input('tenant_domain', '');
        $destSetid = (int) $request->input('dest_dispatcher_setid', 0);
        if ($domainName === '' || $destSetid < 1) {
            return response()->json([
                'message' => 'tenant_domain and dest_dispatcher_setid are required',
            ], 422);
        }

        $domain = Domain::query()->where('domain', $domainName)->first();
        $dispatchers = Dispatcher::query()->where('setid', $destSetid)->get();

        $checks = [
            [
                'name' => 'domain_row',
                'ok' => $domain !== null,
                'detail' => $domain
                    ? "domain={$domainName} setid={$domain->setid}"
                    : "No domain row for {$domainName}",
            ],
            [
                'name' => 'dest_dispatcher_set',
                'ok' => $dispatchers->isNotEmpty(),
                'detail' => $dispatchers->isNotEmpty()
                    ? $dispatchers->count().' destination(s) in setid '.$destSetid
                    : "No dispatcher rows for setid {$destSetid}",
            ],
        ];

        $response = ['current_setid' => $domain?->setid];
        if ($request->has('serving_country')) {
            $country = $request->input('serving_country');
            $dialCode = $request->input('dial_code');
            if (! FleetDomainOwnership::validCountry($country)) {
                return response()->json(['message' => 'Invalid serving_country'], 422);
            }
            if (! (is_string($dialCode) || is_int($dialCode)) || ! preg_match('/^[1-9][0-9]{0,2}$/D', (string) $dialCode)) {
                return response()->json(['message' => 'Invalid dial_code'], 422);
            }
            $dialCode = (string) $dialCode;
            $emergency = [];
            $active = [];
            foreach (DrGateway::query()->where('state', 0)->orderBy('id')->get() as $gw) {
                $attrs = [];
                foreach (explode(';', str_replace(' ', '', (string) $gw->attrs)) as $part) {
                    if (str_contains($part, '=')) {
                        [$k, $v] = explode('=', $part, 2);
                        $attrs[$k] = $v;
                    }
                }
                if (in_array($attrs['role'] ?? '', ['asterisk', 'inbound'], true) || ($attrs['fleet'] ?? '') === 'node') {
                    continue;
                }
                $active[(string) $gw->gwid] = true;
                if (($attrs['country'] ?? '') === $country && ($attrs['emergency'] ?? '') !== 'no') {
                    $emergency[] = (string) $gw->gwid;
                }
            }

            $ordinary = [];
            foreach (DrRule::query()->where('groupid', 0)->get() as $rule) {
                $prefix = ltrim(trim((string) $rule->prefix), '+');
                if (! (str_starts_with($prefix, $dialCode) || str_starts_with($dialCode, $prefix))) {
                    continue;
                }
                foreach (explode(',', (string) $rule->gwlist) as $entry) {
                    $entry = trim($entry);
                    $ids = [$entry];
                    if (str_starts_with($entry, '#')) {
                        $ids = [];
                        if (\Illuminate\Support\Facades\Schema::connection((new DrRule)->getConnectionName())->hasTable('dr_carriers')) {
                            $carrier = \Illuminate\Support\Facades\DB::connection((new DrRule)->getConnectionName())
                                ->table('dr_carriers')->where('carrierid', substr($entry, 1))->first();
                            if ($carrier !== null && (int) ($carrier->state ?? 0) === 0) {
                                $ids = array_map('trim', explode(',', (string) $carrier->gwlist));
                            }
                        }
                    }
                    foreach ($ids as $id) {
                        if (isset($active[$id])) {
                            $ordinary[] = $id;
                        }
                    }
                }
            }
            $ordinary = array_values(array_unique($ordinary));
            $checks[] = [
                'name' => 'country_emergency_carrier',
                'ok' => $emergency !== [],
                'detail' => $emergency !== []
                    ? 'Emergency carriers for '.$country.': '.implode(', ', $emergency)
                    : 'No active SBC emergency carrier for '.$country,
            ];
            $checks[] = [
                'name' => 'country_outbound_carrier',
                'ok' => $ordinary !== [],
                'detail' => $ordinary !== []
                    ? 'Outbound carriers for +'.$dialCode.': '.implode(', ', $ordinary)
                    : 'No active SBC outbound carrier route for +'.$dialCode,
            ];
            $response['serving_country'] = $country;
        }

        $ok = collect($checks)->every(fn (array $c) => $c['ok']);

        return response()->json(array_merge([
            'ok' => $ok,
            'checks' => $checks,
        ], $response));
    }

    public function repoint(Request $request, OpenSIPSMIService $mi): JsonResponse
    {
        $domainName = (string) $request->input('tenant_domain', '');
        $destSetid = (int) $request->input('dest_dispatcher_setid', 0);
        if ($domainName === '' || $destSetid < 1) {
            return response()->json([
                'message' => 'tenant_domain and dest_dispatcher_setid are required',
            ], 422);
        }

        $domain = Domain::query()->where('domain', $domainName)->first();
        if ($domain === null) {
            return response()->json(['message' => "Domain not found: {$domainName}"], 404);
        }

        $destCount = Dispatcher::query()->where('setid', $destSetid)->count();
        if ($destCount < 1) {
            return response()->json([
                'message' => "No dispatcher destinations for setid {$destSetid}",
            ], 422);
        }

        $previous = (int) $domain->setid;
        $domain->setid = $destSetid;
        $country = $request->input('serving_country');
        if ($country !== null && ! FleetDomainOwnership::validCountry($country)) {
            return response()->json(['message' => 'Invalid serving_country'], 422);
        }
        $tenant = trim((string) $request->input('tenant_shortuid', ''));
        $label = trim((string) ($request->input('label') ?: $request->input('description') ?: ''));
        FleetDomainOwnership::stamp(
            $domain,
            $tenant !== '' ? $tenant : null,
            $label !== '' ? $label : null
        );
        if ($country !== null) {
            FleetDomainOwnership::stampCountry($domain, $country);
            if (strlen((string) $domain->attrs) > 255) {
                return response()->json(['message' => 'Domain attributes exceed 255 characters'], 422);
            }
        }
        $domain->save();
        $miOk = $mi->domainReload();

        return response()->json([
            'ok' => $miOk,
            'tenant_domain' => $domainName,
            'previous_setid' => $previous,
            'dest_setid' => $destSetid,
            'label' => FleetDomainOwnership::labelFromAttrs($domain->attrs),
            'serving_country' => (DrGateway::parseAttrs($domain->attrs)['country'] ?? '') ?: null,
            'mi_reload_ok' => $miOk,
        ], $miOk ? 200 : 502);
    }

    public function rollbackRepoint(Request $request, OpenSIPSMIService $mi): JsonResponse
    {
        $domainName = (string) $request->input('tenant_domain', '');
        $previousSetid = (int) $request->input('previous_setid', 0);
        if ($domainName === '' || $previousSetid < 1) {
            return response()->json([
                'message' => 'tenant_domain and previous_setid are required',
            ], 422);
        }

        $domain = Domain::query()->where('domain', $domainName)->first();
        if ($domain === null) {
            return response()->json(['message' => "Domain not found: {$domainName}"], 404);
        }

        $domain->setid = $previousSetid;
        FleetDomainOwnership::stamp($domain);
        $domain->save();
        $miOk = $mi->domainReload();

        return response()->json([
            'ok' => $miOk,
            'tenant_domain' => $domainName,
            'restored_setid' => $previousSetid,
            'mi_reload_ok' => $miOk,
        ], $miOk ? 200 : 502);
    }

    /**
     * S10.5 — list fleet-owned inbound DID delivery rules (catalog reconcile).
     *
     * @return list<array{prefix: string, tenant_shortuid: string, e164_key: string, gwid: string|null, setid: int|null, ruleid: int}>
     */
    public function listDidRules(): JsonResponse
    {
        $rows = DrRule::query()
            ->where('groupid', FleetDidProjector::INBOUND_GROUP)
            ->orderBy('prefix')
            ->get()
            ->filter(static fn (DrRule $r): bool => FleetDidProjector::isFleetOwned($r->attrs));

        $out = [];
        foreach ($rows as $rule) {
            $parsed = DrGateway::parseAttrs($rule->attrs);
            $gwlist = trim((string) $rule->gwlist);
            $gwid = $gwlist !== '' ? trim(explode(',', $gwlist)[0]) : null;
            $setid = $gwid !== null && $gwid !== ''
                ? FleetDidProjector::resolveSetidFromGwid($gwid)
                : null;
            $out[] = [
                'prefix' => (string) $rule->prefix,
                'tenant_shortuid' => (string) ($parsed['tenant'] ?? ''),
                'e164_key' => (string) ($parsed['e164_key'] ?? ''),
                'gwid' => $gwid,
                'setid' => $setid,
                'ruleid' => (int) $rule->ruleid,
            ];
        }

        return response()->json([
            'ok' => true,
            'rules' => array_values($out),
        ]);
    }

    /**
     * S10.5 — project catalog DID ownership onto inbound dr_rules (groupid 1).
     * Body: { dids: [...], dry_run?: bool }
     */
    public function projectDids(Request $request, OpenSIPSMIService $mi): JsonResponse
    {
        $dids = $request->input('dids', []);
        if (! is_array($dids)) {
            return response()->json(['message' => 'dids array required'], 422);
        }
        $dryRun = (bool) $request->boolean('dry_run');
        $ensure = $request->input('ensure_tenants', []);
        if (! is_array($ensure)) {
            $ensure = [];
        }

        $result = \App\Services\FleetDidProjector::project($dids, $dryRun, $ensure);

        $miOk = true;
        if (! $dryRun && ($result['upserted'] !== [] || $result['removed'] !== [])) {
            $miOk = $mi->drReload();
        }
        $result['mi_reload_ok'] = $miOk;

        $projectorOk = $result['ok'];
        $result['ok'] = $projectorOk && $miOk;

        $status = ! $projectorOk ? 422 : ($miOk ? 200 : 502);

        return response()->json(array_merge(['dry_run' => $dryRun], $result), $status);
    }

    /**
     * S10.5 — ensure tenant SIP domain row exists (catalog → edge).
     * Body: { domain, setid, tenant_shortuid?, label?|description? }
     * label/description = catalog-friendly name projected into attrs (Domain Routes UI).
     */
    public function registerDomain(Request $request, OpenSIPSMIService $mi): JsonResponse
    {
        $domainName = strtolower(trim((string) $request->input('domain', '')));
        $setid = (int) $request->input('setid', 0);
        if ($domainName === '' || $setid < 1) {
            return response()->json(['message' => 'domain and setid (>=1) required'], 422);
        }

        $destCount = Dispatcher::query()->where('setid', $setid)->count();
        if ($destCount < 1) {
            return response()->json([
                'message' => "No dispatcher destinations for setid {$setid}",
            ], 422);
        }

        $country = $request->input('serving_country');
        if ($country !== null && ! FleetDomainOwnership::validCountry($country)) {
            return response()->json(['message' => 'Invalid serving_country'], 422);
        }
        $tenant = trim((string) $request->input('tenant_shortuid', ''));
        $label = trim((string) ($request->input('label') ?: $request->input('description') ?: ''));
        $domain = Domain::query()->where('domain', $domainName)->first();
        $created = false;
        if ($domain === null) {
            $domain = new Domain([
                'domain' => $domainName,
                'setid' => $setid,
            ]);
            FleetDomainOwnership::stamp(
                $domain,
                $tenant !== '' ? $tenant : null,
                $label !== '' ? $label : null
            );
            $created = true;
        } else {
            $domain->setid = $setid;
            FleetDomainOwnership::stamp(
                $domain,
                $tenant !== '' ? $tenant : null,
                $label !== '' ? $label : null
            );
        }
        if ($country !== null) {
            FleetDomainOwnership::stampCountry($domain, $country);
            if (strlen((string) $domain->attrs) > 255) {
                return response()->json(['message' => 'Domain attributes exceed 255 characters'], 422);
            }
        }
        $domain->save();
        $miOk = $mi->domainReload();

        return response()->json([
            'ok' => $miOk,
            'created' => $created,
            'domain' => $domainName,
            'setid' => $setid,
            'label' => FleetDomainOwnership::labelFromAttrs($domain->attrs),
            'serving_country' => (DrGateway::parseAttrs($domain->attrs)['country'] ?? '') ?: null,
            'fleet_owned' => true,
            'mi_reload_ok' => $miOk,
        ], $miOk ? 200 : 502);
    }

    /**
     * Fleet Delete — remove tenant SIP domain row (idempotent if already absent).
     * Path param {domain} is URL-decoded (e.g. tenant.example.com).
     */
    public function deleteDomain(string $domain, OpenSIPSMIService $mi): JsonResponse
    {
        $domainName = strtolower(trim(rawurldecode($domain)));
        if ($domainName === '') {
            return response()->json(['message' => 'domain required'], 422);
        }

        $row = Domain::query()->where('domain', $domainName)->first();
        $deleted = false;
        $miOk = true;
        if ($row !== null) {
            $row->delete();
            $deleted = true;
            $miOk = $mi->domainReload();
        }

        return response()->json([
            'ok' => $miOk,
            'deleted' => $deleted,
            'domain' => $domainName,
            'already_absent' => ! $deleted,
            'mi_reload_ok' => $miOk,
        ], $miOk ? 200 : 502);
    }

    /**
     * S10.5 residue — provision node dispatcher set + Asterisk Peer (adapter registerNode).
     * Body: { instance_id, backend_uri, setid?, confirm?, source_ip?, description?, dry_run? }
     */
    public function provisionNode(Request $request, OpenSIPSMIService $mi): JsonResponse
    {
        $instanceId = trim((string) $request->input('instance_id', ''));
        $backendUri = (string) $request->input('backend_uri', '');
        $rawSetid = $request->input('setid');
        $setid = ($rawSetid !== null && $rawSetid !== '') ? (int) $rawSetid : null;
        if ($setid !== null && $setid < 1) {
            $setid = null;
        }
        $confirm = (bool) $request->boolean('confirm');
        $dryRun = (bool) $request->boolean('dry_run');
        $sourceIp = $request->input('source_ip');
        $description = $request->input('description');

        $result = \App\Services\FleetNodeProvisioner::provision(
            $instanceId,
            $backendUri,
            $setid,
            $confirm,
            is_string($description) ? $description : null,
            is_string($sourceIp) ? $sourceIp : null,
            $dryRun
        );

        if (! $result['ok']) {
            return response()->json($result, 422);
        }

        $miOk = true;
        if (! $dryRun) {
            $miOk = $mi->dispatcherReload() && $miOk;
            if (! empty($result['peer_created']) || ! empty($result['peer_updated'])) {
                $miOk = $mi->drReload() && $miOk;
            }
        }
        $result['mi_reload_ok'] = $miOk;
        $result['ok'] = $miOk;

        return response()->json($result, $miOk ? 200 : 502);
    }

    /**
     * Retire fleet-home Fail2ban whitelist rows (decommission or stale IP after EIP change).
     * Body: { instance_id }
     */
    public function retireNodeWhitelist(Request $request): JsonResponse
    {
        $instanceId = trim((string) $request->input('instance_id', ''));
        if ($instanceId === '') {
            return response()->json(['message' => 'instance_id required'], 422);
        }

        $result = \App\Services\FleetNodeProvisioner::retireFail2banWhitelistForInstance($instanceId);
        $status = ($result['ok'] ?? false) ? 200 : 502;

        return response()->json($result, $status);
    }

    /**
     * Sync fleet instance friendly Name → Asterisk Peer + dispatcher descriptions (#5b).
     * Body: { instance_id, description, setid }
     */
    public function syncNodeLabel(Request $request): JsonResponse
    {
        $instanceId = trim((string) $request->input('instance_id', ''));
        $description = trim((string) $request->input('description', ''));
        $setid = (int) $request->input('setid', 0);

        if ($instanceId === '' || $description === '') {
            return response()->json(['message' => 'instance_id and description required'], 422);
        }
        if ($setid < 1) {
            return response()->json(['message' => 'setid (>=1) required'], 422);
        }

        $result = \App\Services\FleetNodeProvisioner::syncNodeDescription($instanceId, $description, $setid);
        $status = ($result['ok'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }

    /**
     * Cold DR + warm-sync step 1: create local zip and upload to S3 (active VIP).
     * Body: { upload?: bool } default true
     */
    public function backup(Request $request): JsonResponse
    {
        $upload = $request->has('upload') ? (bool) $request->boolean('upload') : true;
        try {
            $svc = app(\App\Services\SbcBackupService::class);
            $role = $svc->vipRole();
            if (! ($role['vip_holder'] ?? false)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Backup via fleet API refused on standby — call the VIP / in-service member',
                ], 409);
            }
            $result = $svc->create($upload);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }

        return response()->json(array_merge(['ok' => true], $result));
    }

    /**
     * Warm-sync step 2: pull S3 stamp and restore --db-only (standby only).
     * Body: { stamp?: string, restart?: bool }
     */
    public function warmPull(Request $request): JsonResponse
    {
        $stamp = trim((string) $request->input('stamp', ''));
        $restart = $request->has('restart') ? (bool) $request->boolean('restart') : true;
        try {
            $svc = app(\App\Services\SbcBackupService::class);
            $result = $svc->warmPull($stamp !== '' ? $stamp : null, $restart);
        } catch (\Throwable $e) {
            $code = str_contains($e->getMessage(), 'warm-pull refused') ? 409 : 500;

            return response()->json(['ok' => false, 'message' => $e->getMessage()], $code);
        }

        return response()->json($result);
    }

    /**
     * Phase D after EIP promote: issue/renew Let's Encrypt on the VIP holder.
     * Body: { email?: string, fqdn?: string } — email falls back to PBX3_LE_EMAIL.
     */
    public function leSetup(Request $request): JsonResponse
    {
        try {
            $svc = app(\App\Services\SbcBackupService::class);
            $role = $svc->vipRole();
            if (! ($role['vip_holder'] ?? false)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'LE setup refused on standby — call the VIP / in-service member',
                ], 409);
            }

            $email = trim((string) $request->input('email', ''));
            if ($email === '') {
                $email = trim((string) env('PBX3_LE_EMAIL', ''));
            }
            if ($email === '' || ! str_contains($email, '@')) {
                return response()->json([
                    'ok' => false,
                    'message' => 'email required (body.email or PBX3_LE_EMAIL)',
                ], 422);
            }

            $fqdn = trim((string) $request->input('fqdn', ''));
            $le = app(\App\Services\LetsEncryptService::class);
            if ($fqdn === '') {
                $fqdn = $le->fqdn();
            }

            $status = $le->setup($email, $fqdn !== '' ? $fqdn : null);

            return response()->json(array_merge(['ok' => true], $status));
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
