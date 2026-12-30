<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DrGatewayResource\Pages;
use App\Models\DrGateway;
use App\Models\DrRule;
use App\Services\IdentityPolicy;
use App\Services\NumberDialect;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;

class DrGatewayResource extends Resource
{
    protected static ?string $model = DrGateway::class;

    protected static ?string $navigationIcon = 'lucide-network';

    protected static ?string $navigationLabel = 'Peers';

    protected static ?string $navigationGroup = 'Peering';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'Peer';

    protected static ?string $pluralModelLabel = 'Peers';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Peer')
                    ->description('Logical carriers group several peers: one outbound SIP destination (often a DNS name) plus inbound trust IPs. Same OpenSIPS rows underneath — group key is stored in attrs.')
                    ->schema([
                        Forms\Components\TextInput::make('description')
                            ->label('Name')
                            ->required()
                            ->maxLength(128)
                            ->placeholder('e.g. Upstream carrier inbound 87.238.72.129')
                            ->helperText('Shown in Number routes when choosing where a call goes.')
                            ->columnSpanFull(),
                        Forms\Components\Select::make('peer_role')
                            ->label('Role')
                            ->required()
                            ->options([
                                DrGateway::ROLE_OUTBOUND => 'Outbound destination',
                                DrGateway::ROLE_INBOUND => 'Inbound trust (is_from_gw)',
                                DrGateway::ROLE_ASTERISK => 'Asterisk destination',
                            ])
                            ->live()
                            ->helperText('Outbound: Prefer sip:fqdn:5060 (Route53). Inbound: literal signaling IPs. Asterisk: fleet node IP only (no DNS).'),
                        Forms\Components\TextInput::make('carrier_label')
                            ->label('Carrier')
                            ->required(fn (Forms\Get $get): bool => $get('peer_role') !== DrGateway::ROLE_ASTERISK)
                            ->visible(fn (Forms\Get $get): bool => $get('peer_role') !== DrGateway::ROLE_ASTERISK)
                            ->maxLength(64)
                            ->placeholder('e.g. upstream-carrier')
                            ->helperText('Groups this peer with others for the same provider (stored as carrier=… in attrs).'),
                        Forms\Components\Select::make('number_dialect')
                            ->label('Number dialect')
                            ->options(NumberDialect::presetOptions())
                            ->default(NumberDialect::PRESET_NONE)
                            ->visible(fn (Forms\Get $get): bool => $get('peer_role') !== DrGateway::ROLE_ASTERISK)
                            ->helperText(fn (Forms\Get $get): string => implode(' · ', NumberDialect::examples($get('number_dialect'))))
                            ->live()
                            ->columnSpanFull(),
                        Forms\Components\Select::make('short_call_country')
                            ->label('Country for emergency calls and service codes')
                            ->options([
                                'GB' => 'United Kingdom (GB)',
                                'IE' => 'Ireland (IE)',
                                'US' => 'United States (US)',
                                'CA' => 'Canada (CA)',
                                'FR' => 'France (FR)',
                                'DE' => 'Germany (DE)',
                                'NL' => 'Netherlands (NL)',
                                'CUSTOM' => 'Custom country',
                            ])
                            ->placeholder('Do not use for short calls')
                            ->visible(fn (Forms\Get $get): bool => $get('peer_role') === DrGateway::ROLE_OUTBOUND)
                            ->helperText('Emergency calls and non-emergency service codes from tenants in this country are sent to this carrier.'),
                        Forms\Components\Select::make('short_call_emergency')
                            ->label('Emergency call handling')
                            ->options([
                                'default' => 'Normal priority',
                                'yes' => 'Prefer this carrier for emergency calls',
                                'only' => 'Emergency calls only',
                                'no' => 'Service codes only; no emergency calls',
                            ])
                            ->default('default')
                            ->visible(fn (Forms\Get $get): bool => $get('peer_role') === DrGateway::ROLE_OUTBOUND),
                        Forms\Components\TextInput::make('address')
                            ->label('SIP address')
                            ->required()
                            ->maxLength(128)
                            ->placeholder(fn (Forms\Get $get): string => $get('peer_role') === DrGateway::ROLE_ASTERISK
                                ? 'sip:54.236.153.81:5060'
                                : 'sip:sipipgw.example-carrier.net:5060')
                            ->rules([
                                fn (Forms\Get $get): \Closure => function (string $attribute, $value, \Closure $fail) use ($get): void {
                                    $uri = is_string($value) ? trim($value) : '';
                                    if ($get('peer_role') === DrGateway::ROLE_ASTERISK) {
                                        if (! \App\Support\SipIpUri::isValid($uri)) {
                                            $fail(\App\Support\SipIpUri::MESSAGE);
                                        }

                                        return;
                                    }
                                    if ($uri === '' || ! str_starts_with(strtolower($uri), 'sip:')) {
                                        $fail('Address must be a SIP URI starting with sip:');
                                    }
                                },
                            ])
                            ->helperText(fn (Forms\Get $get): string => $get('peer_role') === DrGateway::ROLE_ASTERISK
                                ? 'Asterisk Peer / Number-route destination: literal IP only (DNS breaks reverse-IP lookup).'
                                : 'FQDN for outbound when the carrier uses DNS; IPs for inbound allow lists.')
                            ->columnSpanFull(),
                        Forms\Components\Select::make('state')
                            ->options([
                                0 => 'Enabled',
                                1 => 'Disabled',
                                2 => 'Temp disabled',
                            ])
                            ->default(0)
                            ->required(),
                    ])
                    ->columns(2),
                Forms\Components\Section::make('Advanced')
                    ->collapsed()
                    ->schema([
                        Forms\Components\TextInput::make('gwid')
                            ->label('Internal ID (gwid)')
                            ->required()
                            ->maxLength(64)
                            ->unique(ignoreRecord: true)
                            ->default(function () {
                                $max = (int) (DrGateway::query()
                                    ->selectRaw('MAX(CAST(gwid AS UNSIGNED)) as m')
                                    ->value('m') ?? 0);

                                return (string) ($max + 1);
                            })
                            ->helperText('Auto-assigned for new peers. Stored in OpenSIPS dr_gateways; rarely edited by hand.'),
                        Forms\Components\TextInput::make('type')
                            ->numeric()
                            ->default(0)
                            ->required(),
                        Forms\Components\TextInput::make('strip')
                            ->numeric()
                            ->default(0)
                            ->required(),
                        Forms\Components\TextInput::make('pri_prefix')
                            ->maxLength(16)
                            ->nullable(),
                        Forms\Components\Select::make('probe_mode')
                            ->options([
                                0 => 'No probing',
                                1 => 'Probe when disabled',
                                2 => 'Always probe',
                            ])
                            ->default(0)
                            ->required(),
                        Forms\Components\TextInput::make('socket')
                            ->maxLength(128)
                            ->nullable(),
                        Forms\Components\TextInput::make('attrs')
                            ->label('attrs (raw)')
                            ->maxLength(255)
                            ->nullable()
                            ->helperText('Escape hatch. Carrier/Role/Dialect above write carrier=, role=, dialect=; other keys are preserved on save.')
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Forms\Components\Section::make('Caller identity')
                    ->description('Defaults follow the usual SIP-trunk recipe. Direct calls present the PBX caller ID on From and the tenant caller ID on P-Asserted-Identity. Hairpin calls keep the original caller on From, put the tenant caller ID on P-Asserted-Identity, and send the diverting PBX caller ID on Diversion. Failover uses the next carrier’s settings.')
                    ->collapsed()
                    ->visible(fn (Forms\Get $get): bool => $get('peer_role') === DrGateway::ROLE_OUTBOUND)
                    ->schema([
                        Forms\Components\Select::make('identity_direct_from')->label('Direct call From')->options(IdentityPolicy::CHOICES)->default('pbx'),
                        Forms\Components\Select::make('identity_direct_pai')->label('Direct call P-Asserted-Identity')->options(IdentityPolicy::CHOICES)->default('tenant'),
                        Forms\Components\Select::make('identity_same_from')->label('Same-carrier hairpin From')->options(IdentityPolicy::CHOICES)->default('original'),
                        Forms\Components\Select::make('identity_same_pai')->label('Same-carrier hairpin P-Asserted-Identity')->options(IdentityPolicy::CHOICES)->default('tenant'),
                        Forms\Components\Select::make('identity_cross_from')->label('Cross-carrier hairpin From')->options(IdentityPolicy::CHOICES)->default('original'),
                        Forms\Components\Select::make('identity_cross_pai')->label('Cross-carrier hairpin P-Asserted-Identity')->options(IdentityPolicy::CHOICES)->default('tenant'),
                        Forms\Components\Select::make('identity_diversion')->label('Diversion')->options(IdentityPolicy::DIVERSION)->default('pbx'),
                        Forms\Components\TextInput::make('identity_from_number')->label('Explicit From number')->maxLength(16),
                        Forms\Components\TextInput::make('identity_pai_number')->label('Explicit P-Asserted-Identity number')->maxLength(16),
                        Forms\Components\TextInput::make('identity_carrier_clid')->label('Carrier caller ID')->maxLength(16),
                        Forms\Components\Select::make('identity_from_format')->label('From format')->options(IdentityPolicy::FORMATS)->default('plus'),
                        Forms\Components\Select::make('identity_pai_format')->label('P-Asserted-Identity format')->options(IdentityPolicy::FORMATS)->default('plus'),
                        Forms\Components\Select::make('identity_diversion_format')->label('Diversion format')->options(IdentityPolicy::FORMATS)->default('plus'),
                    ])
                    ->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('description')
                    ->label('Name')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->placeholder(fn (DrGateway $record) => $record->address),
                Tables\Columns\TextColumn::make('peer_role_badge')
                    ->label('Role')
                    ->badge()
                    ->state(fn (DrGateway $record): string => $record->peerRoleLabel())
                    ->color(fn (DrGateway $record): string => match ($record->peerRole()) {
                        DrGateway::ROLE_OUTBOUND => 'info',
                        DrGateway::ROLE_INBOUND => 'warning',
                        DrGateway::ROLE_ASTERISK => 'success',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('number_dialect_badge')
                    ->label('Dialect')
                    ->badge()
                    ->state(function (DrGateway $record): string {
                        if ($record->peerRole() === DrGateway::ROLE_ASTERISK) {
                            return '—';
                        }
                        $d = $record->numberDialect();

                        return $d !== '' ? $d : 'none';
                    })
                    ->color(fn (string $state): string => match ($state) {
                        '—', 'none' => 'gray',
                        'uk-magrathea', 'uk-gamma' => 'success',
                        'strict-plus-e164' => 'info',
                        default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('address')
                    ->label('SIP address')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                Tables\Columns\TextColumn::make('used_by')
                    ->label('Used by routes')
                    ->state(function (DrGateway $record): string {
                        $gwid = (string) $record->gwid;
                        $counts = DrRule::query()
                            ->whereRaw("FIND_IN_SET(?, REPLACE(gwlist, ' ', ''))", [$gwid])
                            ->selectRaw('groupid, COUNT(*) as c')
                            ->groupBy('groupid')
                            ->pluck('c', 'groupid');
                        $inbound = (int) ($counts['1'] ?? 0);
                        $outbound = (int) ($counts['0'] ?? 0);
                        $parts = [];
                        if ($inbound > 0) {
                            $parts[] = $inbound === 1 ? '1 inbound' : "{$inbound} inbound";
                        }
                        if ($outbound > 0) {
                            $parts[] = $outbound === 1 ? '1 outbound' : "{$outbound} outbound";
                        }

                        return $parts === [] ? '—' : implode(' · ', $parts);
                    })
                    ->url(function (DrGateway $record): ?string {
                        $gwid = (string) $record->gwid;
                        $used = DrRule::query()
                            ->whereRaw("FIND_IN_SET(?, REPLACE(gwlist, ' ', ''))", [$gwid])
                            ->exists();
                        if (! $used) {
                            return null;
                        }

                        return DrRuleResource::getUrl('index', [
                            'tableFilters' => [
                                'peer' => [
                                    'value' => $gwid,
                                ],
                            ],
                        ]);
                    })
                    ->color(fn (string $state): string => $state === '—' ? 'gray' : 'primary'),
                Tables\Columns\TextColumn::make('state')
                    ->badge()
                    ->formatStateUsing(fn ($state) => match ((int) $state) {
                        0 => 'Enabled',
                        1 => 'Disabled',
                        2 => 'Temp disabled',
                        default => (string) $state,
                    })
                    ->color(fn ($state) => match ((int) $state) {
                        0 => 'success',
                        1 => 'danger',
                        default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('gwid')
                    ->label('ID')
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->copyable(),
            ])
            ->defaultGroup('attrs')
            ->groups([
                Group::make('attrs')
                    ->label('Carrier')
                    ->getKeyFromRecordUsing(fn (DrGateway $record): string => $record->peerGroupKey())
                    ->getTitleFromRecordUsing(fn (DrGateway $record): string => $record->carrierGroupTitle())
                    ->groupQueryUsing(fn ($query) => $query)
                    ->orderQueryUsing(function ($query, string $direction) {
                        // Do NOT order by raw attrs — that splits Asterisk homes
                        // (carrier=asterisk… vs fleet=node;role=asterisk…) across SBC rows.
                        $dir = strtolower($direction) === 'desc' ? 'DESC' : 'ASC';

                        return $query
                            ->orderByRaw(
                                "CASE
                                    WHEN attrs LIKE '%role=asterisk%' THEN 0
                                    WHEN attrs LIKE '%carrier=%' THEN 1
                                    ELSE 2
                                END {$dir}"
                            )
                            ->orderBy('description', $dir)
                            ->orderByRaw('CAST(gwid AS UNSIGNED)');
                    }),
            ])
            ->defaultSort('description')
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make()
                    ->before(function (DrGateway $record, Tables\Actions\DeleteAction $action) {
                        $gwid = (string) $record->gwid;
                        $referenced = DrRule::query()
                            ->whereRaw("FIND_IN_SET(?, REPLACE(gwlist, ' ', ''))", [$gwid])
                            ->exists();
                        if ($referenced) {
                            Notification::make()
                                ->title('Cannot delete peer')
                                ->body('This peer is still selected on one or more number routes. Edit or remove those routes first.')
                                ->danger()
                                ->send();
                            $action->cancel();
                        }
                    })
                    ->after(function () {
                        if (! app(\App\Services\OpenSIPSMIService::class)->drReload()) {
                            Notification::make()
                                ->title('Peer deleted — reload failed')
                                ->body('The peer was deleted, but OpenSIPS drouting reload (dr_reload) failed. Routing may be stale until reloaded.')
                                ->warning()
                                ->send();
                        }
                    }),
            ])
            ->bulkActions([]);
    }

    /**
     * Apply Carrier / Role form fields into attrs before persist.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyCarrierFieldsToData(array $data): array
    {
        $role = $data['peer_role'] ?? null;
        $label = $data['carrier_label'] ?? null;
        $dialect = $data['number_dialect'] ?? null;
        unset($data['carrier_label'], $data['peer_role'], $data['number_dialect']);
        $hasCountry = array_key_exists('short_call_country', $data);
        $hasEmergency = array_key_exists('short_call_emergency', $data);
        $shortCountry = (string) ($data['short_call_country'] ?? '');
        $shortEmergency = (string) ($data['short_call_emergency'] ?? '');
        unset($data['short_call_country'], $data['short_call_emergency']);
        foreach (array_keys($data) as $key) {
            if (str_starts_with((string) $key, 'identity_')) {
                unset($data[$key]);
            }
        }

        // Asterisk homes are not carriers — never keep a stale carrier= slug.
        if ($role === DrGateway::ROLE_ASTERISK) {
            $label = null;
            $dialect = null;
        }

        $gw = new DrGateway;
        $gw->attrs = $data['attrs'] ?? null;
        $gw->setCarrierAttrs(
            is_string($label) ? $label : null,
            is_string($role) ? $role : null,
            is_string($dialect) ? $dialect : null
        );
        if (($hasCountry || $hasEmergency) && $role !== DrGateway::ROLE_ASTERISK && $role !== DrGateway::ROLE_INBOUND) {
            $pairs = DrGateway::parseAttrs($gw->attrs);
            if ($hasCountry) {
                if ($shortCountry !== '') {
                    $pairs['country'] = $shortCountry;
                } else {
                    unset($pairs['country']);
                }
            }
            if ($hasEmergency) {
                if (in_array($shortEmergency, ['yes', 'only', 'no'], true)) {
                    $pairs['emergency'] = $shortEmergency;
                } else {
                    unset($pairs['emergency']);
                }
            }
            $formatted = DrGateway::formatAttrs($pairs);
            $gw->attrs = $formatted !== '' ? $formatted : null;
        }
        $data['attrs'] = $gw->attrs;

        return $data;
    }

    /** @param  array<string, mixed>  $form */
    public static function identityPolicyFromForm(array $form): string
    {
        return IdentityPolicy::format([
            'direct_from' => $form['identity_direct_from'] ?? '',
            'direct_pai' => $form['identity_direct_pai'] ?? '',
            'same_from' => $form['identity_same_from'] ?? '',
            'same_pai' => $form['identity_same_pai'] ?? '',
            'cross_from' => $form['identity_cross_from'] ?? '',
            'cross_pai' => $form['identity_cross_pai'] ?? '',
            'diversion' => $form['identity_diversion'] ?? '',
            'from_number' => $form['identity_from_number'] ?? '',
            'pai_number' => $form['identity_pai_number'] ?? '',
            'carrier_clid' => $form['identity_carrier_clid'] ?? '',
            'from_format' => $form['identity_from_format'] ?? '',
            'pai_format' => $form['identity_pai_format'] ?? '',
            'diversion_format' => $form['identity_diversion_format'] ?? '',
        ]);
    }

    public static function saveCarrierIdentity(?string $carrier, string $policy): void
    {
        $carrier = DrGateway::normalizeCarrierSlug($carrier);
        if ($carrier === '' || ! Schema::hasTable('pbx3_carrier_identity')) {
            return;
        }
        if ($policy === '' || $policy === IdentityPolicy::format([
            'direct_from' => 'pbx',
            'direct_pai' => 'tenant',
            'same_from' => 'original',
            'same_pai' => 'tenant',
            'cross_from' => 'original',
            'cross_pai' => 'tenant',
            'diversion' => 'pbx',
            'from_format' => 'plus',
            'pai_format' => 'plus',
            'diversion_format' => 'plus',
        ])) {
            DB::table('pbx3_carrier_identity')->where('carrier', $carrier)->delete();
            return;
        }
        DB::table('pbx3_carrier_identity')->updateOrInsert(
            ['carrier' => $carrier],
            ['policy' => $policy]
        );
    }

    /** @return array<string, string> */
    public static function identityFormFromCarrier(?string $carrier): array
    {
        $defaults = [
            'identity_direct_from' => 'pbx',
            'identity_direct_pai' => 'tenant',
            'identity_same_from' => 'original',
            'identity_same_pai' => 'tenant',
            'identity_cross_from' => 'original',
            'identity_cross_pai' => 'tenant',
            'identity_diversion' => 'pbx',
            'identity_from_number' => '',
            'identity_pai_number' => '',
            'identity_carrier_clid' => '',
            'identity_from_format' => 'plus',
            'identity_pai_format' => 'plus',
            'identity_diversion_format' => 'plus',
        ];
        $carrier = DrGateway::normalizeCarrierSlug($carrier);
        if ($carrier === '' || ! Schema::hasTable('pbx3_carrier_identity')) {
            return $defaults;
        }
        $raw = (string) (DB::table('pbx3_carrier_identity')->where('carrier', $carrier)->value('policy') ?? '');
        $pairs = IdentityPolicy::parse($raw);
        foreach ($pairs as $key => $value) {
            $formKey = 'identity_'.$key;
            if (array_key_exists($formKey, $defaults)) {
                $defaults[$formKey] = $value;
            }
        }

        return $defaults;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDrGateways::route('/'),
            'create' => Pages\CreateDrGateway::route('/create'),
            'edit' => Pages\EditDrGateway::route('/{record}/edit'),
        ];
    }
}
