<?php

declare(strict_types=1);

namespace PelicanProvisioner\Filament\Admin\Resources\ResourceQuotas;

use App\Enums\CustomizationKey;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Models\Egg;
use App\Models\Node;
use App\Models\User;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use PelicanProvisioner\Domain\AccessMode;
use PelicanProvisioner\Domain\InvalidResourceAmountException;
use PelicanProvisioner\Domain\PositiveId;
use PelicanProvisioner\Domain\QuotaAllowlist;
use PelicanProvisioner\Domain\QuotaLimits;
use PelicanProvisioner\Domain\ResourceAmounts;
use PelicanProvisioner\Filament\Admin\AdminAudience;
use PelicanProvisioner\Filament\Admin\Resources\ResourceQuotas\Pages\ManageResourceQuotas;
use PelicanProvisioner\Models\ResourceQuota;
use PelicanProvisioner\Providers\PelicanProvisionerServiceProvider;
use PelicanProvisioner\Services\MemoryUnit;
use PelicanProvisioner\Services\UsageQuery;
use Throwable;

class ResourceQuotaResource extends Resource
{
    protected static ?string $model = ResourceQuota::class;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-cube-plus';

    public static function canAccess(): bool
    {
        return app()->providerIsLoaded(PelicanProvisionerServiceProvider::class) && parent::canAccess();
    }

    /** A link to a route that is missing, because the routes were cached while the plugin was disabled, would take every page with this menu down. */
    public static function shouldRegisterNavigation(): bool
    {
        return Route::has(static::getRouteBaseName().'.index') && parent::shouldRegisterNavigation();
    }

    public static function getNavigationLabel(): string
    {
        return trans_choice('pelican-provisioner::strings.user_resource_limits', 2);
    }

    public static function getModelLabel(): string
    {
        return trans_choice('pelican-provisioner::strings.user_resource_limits', 1);
    }

    public static function getPluralModelLabel(): string
    {
        return trans_choice('pelican-provisioner::strings.user_resource_limits', 2);
    }

    public static function getNavigationGroup(): ?string
    {
        if (user()?->getCustomization(CustomizationKey::TopNavigation) === 'topbar') {
            return null;
        }

        return trans('admin/dashboard.user');
    }

    public static function getNavigationBadge(): ?string
    {
        try {
            $count = Cache::remember(
                ResourceQuota::COUNT_CACHE_KEY,
                60,
                static fn (): int => ResourceQuota::query()->count(),
            );
        } catch (Throwable) {
            return null;
        }

        return $count > 0 ? (string) $count : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->select(['id', 'user_id', 'cpu', 'memory', 'disk', 'server_limit', 'egg_mode', 'node_mode', 'allow_all_eggs', 'allowed_egg_ids', 'allowed_node_ids', 'created_at', 'updated_at'])
            ->with(['user:id,username,email'])
            ->withCount('ownedServers as servers_used');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('user.username')
                    ->label(trans_choice('pelican-provisioner::strings.user', 1))
                    ->icon('tabler-user')
                    ->searchable(query: function (Builder $query, string $search): void {
                        AdminAudience::matchingUsers($query, $search);
                    })
                    ->url(fn (ResourceQuota $quota): ?string => $quota->user !== null && user()?->can('update', $quota->user)
                        ? EditUser::getUrl(['record' => $quota->user])
                        : null),
                ...self::limitColumns(),
                TextColumn::make('servers_used')
                    ->label(trans('pelican-provisioner::strings.servers'))
                    ->badge(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->hidden(fn (ResourceQuota $record): bool => static::getEditAuthorizationResponse($record)->allowed()),
                EditAction::make(),
                DeleteAction::make()
                    ->modalDescription(trans('pelican-provisioner::strings.admin.delete_override')),
            ])
            ->toolbarActions([
                CreateAction::make()->createAnother(false),
            ])
            ->emptyStateIcon('tabler-cube-plus')
            ->emptyStateDescription(fn (HasTable $livewire): ?string => $livewire->hasTableSearch() ? null : trans('pelican-provisioner::strings.admin.empty'))
            ->defaultSort('id', 'desc')
            ->paginationMode(PaginationMode::Simple)
            ->paginated([10, 25, 50])
            ->deferLoading();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(trans_choice('pelican-provisioner::strings.user_resource_limits', 1))
                    // The modal schema is two columns. Without a full span the card sits in the left half and the right half is empty. trans_choice picks "Quota"; trans() would print the raw "Quota|Quotas" string.
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        Select::make('user_id')
                            ->label(trans_choice('pelican-provisioner::strings.user', 1))
                            ->required()
                            ->prefixIcon('tabler-user')
                            ->relationship(
                                name: 'user',
                                titleAttribute: 'username',
                                modifyQueryUsing: fn (Builder $query): Builder => self::selectableUsers($query)->select(['id', 'username', 'email'])->orderBy('username'),
                            )
                            ->searchable(self::canSeeEmails() ? ['username', 'email'] : ['username'])
                            ->searchDebounce(300)
                            ->getOptionLabelFromRecordUsing(fn (User $user): string => self::canSeeEmails() ? $user->username.' ('.$user->email.')' : (string) $user->username)
                            ->rules([
                                fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    if (!AdminAudience::accepts($value)) {
                                        $fail(trans('pelican-provisioner::strings.admin.cannot_target'));
                                    }
                                },
                            ])
                            ->unique(table: 'provisioner_quotas', column: 'user_id')
                            ->validationMessages(['unique' => trans('pelican-provisioner::strings.admin.already_has_override')])
                            ->dehydrated(fn (?ResourceQuota $record): bool => $record === null)
                            ->disabled(fn (?ResourceQuota $record): bool => $record !== null)
                            ->columnSpanFull(),
                        ...self::limitFields(),
                        ...self::allowlistFields(),
                        TextEntry::make('current_usage')
                            ->label(trans('pelican-provisioner::strings.admin.usage_heading'))
                            ->visible(fn (?ResourceQuota $record): bool => $record !== null)
                            ->state(function (?ResourceQuota $record): string {
                                if (!$record instanceof ResourceQuota) {
                                    return '';
                                }

                                $usage = app(UsageQuery::class)->forOwner((int) $record->user_id);
                                $suffix = self::suffix();

                                $text = trans('pelican-provisioner::strings.admin.usage', [
                                    'cpu' => $usage->cpu,
                                    'memory' => $usage->memory,
                                    'disk' => $usage->disk,
                                    'suffix' => $suffix,
                                    'servers' => $usage->servers,
                                ]);
                                $usedUp = array_keys(array_filter([
                                    trans('pelican-provisioner::strings.cpu') => $record->cpu > 0 && $usage->unlimitedCpuServers > 0,
                                    trans('pelican-provisioner::strings.memory') => $record->memory > 0 && $usage->unlimitedMemoryServers > 0,
                                    trans('pelican-provisioner::strings.disk') => $record->disk > 0 && $usage->unlimitedDiskServers > 0,
                                ]));

                                return $usedUp === [] ? $text : $text.' '.trans('pelican-provisioner::strings.admin.usage_unlimited', ['resources' => implode(', ', $usedUp)]);
                            })
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('user.username')
                ->label(trans_choice('pelican-provisioner::strings.user', 1)),
            TextEntry::make('cpu')
                ->label(trans('pelican-provisioner::strings.cpu'))
                ->formatStateUsing(fn (int $state): string => self::formatAmount($state, '%')),
            TextEntry::make('memory')
                ->label(trans('pelican-provisioner::strings.memory'))
                ->formatStateUsing(fn (int $state): string => self::formatAmount($state, self::suffix())),
            TextEntry::make('disk')
                ->label(trans('pelican-provisioner::strings.disk'))
                ->formatStateUsing(fn (int $state): string => self::formatAmount($state, self::suffix())),
            TextEntry::make('server_limit')
                ->label(trans('pelican-provisioner::strings.server_limit'))
                ->placeholder(trans('pelican-provisioner::strings.no_limit'))
                ->formatStateUsing(fn (?int $state): string => $state === null || $state === 0
                    ? trans('pelican-provisioner::strings.no_limit')
                    : (string) $state),
            TextEntry::make('egg_mode')
                ->label(trans('pelican-provisioner::strings.admin.egg_mode'))
                ->state(fn (ResourceQuota $record): string => $record->accessRules()['eggs']),
            TextEntry::make('node_mode')
                ->label(trans('pelican-provisioner::strings.admin.node_mode'))
                ->state(fn (ResourceQuota $record): string => $record->accessRules()['nodes']),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageResourceQuotas::route('/'),
        ];
    }

    /** The rest of the panel does not let normal admins target root admins, so they cannot hand them a quota either. */
    public static function selectableUsers(Builder $query): Builder
    {
        return AdminAudience::selectableUsers($query);
    }

    public static function canSeeEmails(): bool
    {
        return AdminAudience::canSeeEmails();
    }

    /** @return list<TextColumn> */
    public static function limitColumns(): array
    {
        return [
            TextColumn::make('cpu')
                ->label(trans('pelican-provisioner::strings.cpu'))
                ->badge()
                ->formatStateUsing(fn (int $state): string => self::formatAmount($state, '%')),
            TextColumn::make('memory')
                ->label(trans('pelican-provisioner::strings.memory'))
                ->badge()
                ->formatStateUsing(fn (int $state): string => self::formatAmount($state, self::suffix())),
            TextColumn::make('disk')
                ->label(trans('pelican-provisioner::strings.disk'))
                ->badge()
                ->formatStateUsing(fn (int $state): string => self::formatAmount($state, self::suffix())),
            TextColumn::make('server_limit')
                ->label(trans('pelican-provisioner::strings.server_limit'))
                ->badge()
                ->placeholder(trans('pelican-provisioner::strings.no_limit'))
                ->formatStateUsing(fn (?int $state): string => $state === null || $state === 0
                    ? trans('pelican-provisioner::strings.no_limit')
                    : (string) $state),
        ];
    }

    /** @return list<TextInput> */
    public static function limitFields(): array
    {
        return [
            self::quotaField('cpu', '%'),
            self::quotaField('memory', MemoryUnit::name()),
            self::quotaField('disk', MemoryUnit::name()),
            TextInput::make('server_limit')
                ->label(trans('pelican-provisioner::strings.server_limit'))
                ->helperText(trans('pelican-provisioner::strings.hint_server_limit'))
                ->integer()
                ->required()
                ->minValue(0)
                ->maxValue(self::amountMaximum('server_limit'))
                ->rules([self::amountRule()])
                ->formatStateUsing(self::serverLimitState()),
        ];
    }

    /** @return array<int, Select|Toggle> */
    public static function allowlistFields(): array
    {
        return [
            self::modeField('egg_mode', 'admin.egg_mode', 'admin.egg_mode_help'),
            Select::make('allowed_egg_ids')
                ->label(trans('pelican-provisioner::strings.admin.eggs'))
                ->helperText(trans('pelican-provisioner::strings.admin.eggs_help'))
                ->options(fn (): array => self::eggOptions())
                ->multiple()
                ->searchable()
                ->preload(false)
                ->visible(fn (Get $get): bool => self::showsSelection($get('egg_mode'), (bool) $get('allow_all_eggs')))
                ->rules([self::idListRule()])
                ->formatStateUsing(fn (mixed $state): array => self::existingIds(Egg::query(), $state))
                ->dehydrateStateUsing(fn (mixed $state, Get $get): ?array => self::selectionForStorage($state, $get('egg_mode'), (bool) $get('allow_all_eggs')))
                ->columnSpanFull(),
            Toggle::make('allow_all_eggs')
                ->label(trans('pelican-provisioner::strings.admin.all_eggs'))
                ->helperText(trans('pelican-provisioner::strings.admin.all_eggs_help'))
                ->inline(false)
                ->live()
                ->visible(fn (Get $get): bool => AccessMode::parse($get('egg_mode')) === AccessMode::Overwrite)
                ->dehydrateStateUsing(fn (mixed $state, Get $get): bool => AccessMode::parse($get('egg_mode')) === AccessMode::Overwrite && (bool) $state)
                ->columnSpanFull(),
            // Leaving out only the hidden nodes would not be enough. Changing the mode alone can turn a removed node into an added one.
            self::modeField('node_mode', 'admin.node_mode', 'admin.node_mode_help')
                ->disabled(fn (?ResourceQuota $record): bool => self::namesForeignNode($record))
                // Older versions kept the list when the mode was removed. It has no effect, and may name nodes this administrator cannot see.
                ->afterStateHydrated(function (mixed $state, Set $set): void {
                    if (AccessMode::parse($state) === null) {
                        $set('allowed_node_ids', []);
                    }
                }),
            Select::make('allowed_node_ids')
                ->label(trans('pelican-provisioner::strings.admin.nodes'))
                ->helperText(fn (?ResourceQuota $record): string => self::namesForeignNode($record)
                    ? trans('pelican-provisioner::strings.admin.nodes_locked')
                    : trans('pelican-provisioner::strings.admin.nodes_help'))
                ->options(fn (): array => self::nodeOptions())
                ->disabled(fn (?ResourceQuota $record): bool => self::namesForeignNode($record))
                // A locked list holds nodes that are not among the options. It is not saved, so it must not block the other fields either.
                ->validatedWhenNotDehydrated(false)
                ->multiple()
                ->searchable()
                ->preload(false)
                ->visible(fn (Get $get): bool => AccessMode::parse($get('node_mode')) !== null)
                ->rules([self::idListRule()])
                ->formatStateUsing(fn (mixed $state): array => self::existingIds(Node::query(), $state))
                ->dehydrateStateUsing(fn (mixed $state, Get $get): ?array => self::selectionForStorage($state, $get('node_mode'), false))
                ->columnSpanFull(),
        ];
    }

    private static function modeField(string $name, string $label, string $help): Select
    {
        return Select::make($name)
            ->label(trans('pelican-provisioner::strings.'.$label))
            ->helperText(trans('pelican-provisioner::strings.'.$help))
            ->options([
                AccessMode::Additive->value => trans('pelican-provisioner::strings.admin.mode_additive'),
                AccessMode::Negative->value => trans('pelican-provisioner::strings.admin.mode_negative'),
                AccessMode::Overwrite->value => trans('pelican-provisioner::strings.admin.mode_overwrite'),
            ])
            ->placeholder(trans('pelican-provisioner::strings.admin.mode_inherit'))
            ->nullable()
            ->live()
            ->rules([self::modeRule()])
            ->dehydrateStateUsing(fn (mixed $state): ?string => AccessMode::parse($state)?->value)
            ->columnSpanFull();
    }

    private static function showsSelection(mixed $mode, bool $allowAllEggs): bool
    {
        $parsed = AccessMode::parse($mode);

        return $parsed !== null && !($parsed === AccessMode::Overwrite && $allowAllEggs);
    }

    private static function selectionForStorage(mixed $state, mixed $mode, bool $allowAllEggs): ?array
    {
        if (!self::showsSelection($mode, $allowAllEggs)) {
            return null;
        }

        return QuotaAllowlist::ids($state);
    }

    /**
     * One id that is no longer an option would make the form refuse the whole selection. Pass a query for every row, not only the offered ones, so an id this administrator cannot see is kept.
     *
     * @return list<int>
     */
    private static function existingIds(Builder $query, mixed $ids): array
    {
        $ids = QuotaAllowlist::ids($ids);

        return array_values(array_intersect($ids, $query->whereIn('id', $ids)->pluck('id')->all()));
    }

    /** An amount saved before ABSOLUTE_MAX was lowered may stay, or nothing else on that quota could be edited. */
    private static function amountMaximum(string $name): Closure
    {
        return fn (?ResourceQuota $record): int => max(ResourceAmounts::ABSOLUTE_MAX, (int) $record?->getAttribute($name));
    }

    private static function amountRule(): Closure
    {
        // Filament evaluates a rule closure while building validation. The inner closure is the Laravel rule, which receives $attribute itself.
        return fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            try {
                QuotaLimits::parse($value);
            } catch (InvalidResourceAmountException) {
                $fail(trans('pelican-provisioner::strings.admin.invalid_quota', ['max' => ResourceAmounts::ABSOLUTE_MAX]));
            }
        };
    }

    /** A copied quota can have no server limit at all. That means the same as 0, but the required field would refuse it. */
    private static function serverLimitState(): Closure
    {
        return fn (mixed $state, string $operation): mixed => $operation === 'create' ? $state : $state ?? 0;
    }

    private static function modeRule(): Closure
    {
        return fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (AccessMode::parse($value) === null) {
                $fail(trans('pelican-provisioner::strings.admin.invalid_mode'));
            }
        };
    }

    private static function idListRule(): Closure
    {
        return fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '' || $value === []) {
                return;
            }

            if (!is_array($value)) {
                $fail(trans('pelican-provisioner::strings.admin.invalid_allowlist'));

                return;
            }

            foreach ($value as $item) {
                if (PositiveId::parse($item) === null) {
                    $fail(trans('pelican-provisioner::strings.admin.invalid_allowlist'));

                    return;
                }
            }
        };
    }

    /** @return array<int|string, string> */
    private static function eggOptions(): array
    {
        return Egg::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * A role can limit an administrator to some nodes. The rest of the panel only offers them those.
     *
     * @return array<int|string, string>
     */
    private static function nodeOptions(): array
    {
        return user()?->accessibleNodes()->orderBy('name')->pluck('name', 'id')->all() ?? [];
    }

    /** Whether the override names an existing node that the current administrator may not use. */
    private static function namesForeignNode(?ResourceQuota $record): bool
    {
        $actor = user();

        return $record !== null && $actor instanceof User && $record->namesNodeHiddenFrom($actor);
    }

    private static function quotaField(string $name, string $suffix): TextInput
    {
        return TextInput::make($name)
            ->label(trans('pelican-provisioner::strings.'.$name))
            ->helperText(trans('pelican-provisioner::strings.hint_unlimited'))
            ->required()
            ->integer()
            ->minValue(0)
            ->maxValue(self::amountMaximum($name))
            ->rules([self::amountRule()])
            ->suffix($suffix);
    }

    private static function formatAmount(int $value, string $suffix): string
    {
        return $value > 0 ? $value.$suffix : trans('pelican-provisioner::strings.unlimited');
    }

    private static function suffix(): string
    {
        return ' '.MemoryUnit::name();
    }
}
