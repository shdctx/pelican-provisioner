<?php

declare(strict_types=1);

namespace PelicanProvisioner\Filament\App\Pages;

use App\Enums\StartupVariableType;
use App\Filament\Components\Forms\Fields\StartupVariable;
use App\Filament\Server\Pages\Console;
use App\Models\Egg;
use App\Models\EggVariable;
use App\Models\Node;
use App\Models\User;
use App\Services\Servers\RandomWordService;
use BackedEnum;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\InteractsWithFormActions;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use PelicanProvisioner\Domain\AccessMode;
use PelicanProvisioner\Domain\DeploymentSettings;
use PelicanProvisioner\Domain\Grant;
use PelicanProvisioner\Domain\InvalidResourceAmountException;
use PelicanProvisioner\Domain\PositiveId;
use PelicanProvisioner\Domain\ProvisioningException;
use PelicanProvisioner\Domain\ProvisioningFailure;
use PelicanProvisioner\Domain\QuotaAllowlist;
use PelicanProvisioner\Domain\QuotaPolicy;
use PelicanProvisioner\Domain\ResourceAmountParser;
use PelicanProvisioner\Domain\ResourceAmounts;
use PelicanProvisioner\Filament\App\Widgets\QuotaOverview;
use PelicanProvisioner\Services\QuotaAccess;
use PelicanProvisioner\Services\ServerProvisioner;
use PelicanProvisioner\Services\SettingsRepository;
use PelicanProvisioner\Services\UsageQuery;
use Throwable;

/**
 * $data has to be a public Livewire property or the wizard submits empty fields. The create button is type=button with wire:click because the wizard action is not inside a form, so a submit button does not call save. Because the client can change anything in $data, a startup row keeps only its variable name there. Its label, rules, and whether it can be edited come from the database.
 *
 * @property Schema $form
 */
class CreateServerPage extends Page
{
    use InteractsWithFormActions;
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'tabler-cube-plus';

    protected static ?string $slug = 'create-server';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.server.pages.server-form-page';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<int|string, string>|null */
    private ?array $eggOptionCache = null;

    /** @var array<int, string|null> */
    private array $eggDescriptions = [];

    /** @var array<int, array<string, EggVariable>> */
    private array $trustedVariableCache = [];

    /** @var Collection<int, Node>|null */
    private ?Collection $nodeCache = null;

    public function getTitle(): string
    {
        return trans('pelican-provisioner::strings.create_server');
    }

    public static function canAccess(): bool
    {
        if (config('panel.demo')) {
            return false;
        }

        $actor = user();

        return $actor instanceof User && app(QuotaAccess::class)->canOpen((int) $actor->id);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $name = '';

        try {
            $name = app(RandomWordService::class)->word();
        } catch (Throwable) {
            $name = '';
        }

        $this->form->fill([
            'name' => $name,
            'variables' => [],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Wizard::make([
                    Step::make('details')
                        ->label(trans('pelican-provisioner::strings.steps.details'))
                        ->description(trans('pelican-provisioner::strings.steps.details_help'))
                        ->icon('tabler-server')
                        ->schema([
                            TextInput::make('name')
                                ->label(trans('pelican-provisioner::strings.name'))
                                ->prefixIcon('tabler-server')
                                ->required()
                                ->maxLength(255)
                                ->columnSpanFull(),
                            Select::make('egg_id')
                                ->label(trans('pelican-provisioner::strings.egg'))
                                ->prefixIcon('tabler-egg')
                                ->options(fn (): array => $this->eggOptions())
                                ->placeholder(fn (): string => $this->eggOptions() === []
                                    ? trans('pelican-provisioner::strings.'.(app(SettingsRepository::class)->current()->createUsable ? 'no_eggs' : 'notifications.invalid_settings'))
                                    : trans('pelican-provisioner::strings.select_egg'))
                                ->required()
                                ->searchable()
                                ->live()
                                ->afterStateUpdated(function ($state, Set $set): void {
                                    $set('variables', $this->variableState($state));
                                })
                                ->columnSpanFull(),
                            TextEntry::make('egg_description')
                                ->label(trans('pelican-provisioner::strings.egg_description'))
                                ->state(function (Get $get): ?string {
                                    $eggId = $get('egg_id');

                                    if (!is_numeric($eggId)) {
                                        return null;
                                    }

                                    $description = $this->eggDescriptions[(int) $eggId] ?? null;

                                    return is_string($description) ? $description : null;
                                })
                                ->visible(fn (Get $get): bool => filled($get('egg_id')))
                                ->columnSpanFull(),
                        ]),
                    Step::make('resources')
                        ->label(trans('pelican-provisioner::strings.steps.resources'))
                        ->description(trans('pelican-provisioner::strings.steps.resources_help'))
                        ->icon('tabler-cpu')
                        ->columns(3)
                        ->schema([
                            $this->resourceField('cpu', 'cpu', '%'),
                            $this->resourceField('memory', 'memory', $this->memorySuffix()),
                            $this->resourceField('disk', 'disk', $this->memorySuffix()),
                            Select::make('node_id')
                                ->label(trans('pelican-provisioner::strings.node'))
                                ->prefixIcon('tabler-server-2')
                                ->options(fn (Get $get): array => $this->nodeOptions($get('cpu'), $get('memory'), $get('disk')))
                                ->visible(fn (): bool => $this->restrictsNodes())
                                ->required(fn (): bool => $this->restrictsNodes())
                                ->validationMessages([
                                    'required' => fn (Get $get): ?string => $this->noNodeHasRoom($get('cpu'), $get('memory'), $get('disk'))
                                        ? trans('pelican-provisioner::strings.notifications.no_viable_node_found')
                                        : null,
                                    'in' => fn (Get $get, mixed $state): ?string => match (true) {
                                        $this->requestedAmounts($get('cpu'), $get('memory'), $get('disk')) === null => trans('pelican-provisioner::strings.node_needs_sizes'),
                                        $this->chosenNodeIsFull($state, $get('cpu'), $get('memory'), $get('disk')) => trans('pelican-provisioner::strings.notifications.chosen_node_full'),
                                        default => null,
                                    },
                                ])
                                // The list keeps the text for no options it was first drawn with, so it cannot give the reason itself.
                                ->helperText(fn (Get $get): ?string => $this->requestedAmounts($get('cpu'), $get('memory'), $get('disk')) === null
                                    ? trans('pelican-provisioner::strings.node_needs_sizes')
                                    : null)
                                ->searchable()
                                ->columnSpanFull(),
                        ]),
                    Step::make('startup')
                        ->label(trans('pelican-provisioner::strings.steps.startup'))
                        ->description(trans('pelican-provisioner::strings.steps.startup_help'))
                        ->icon('tabler-player-play')
                        ->schema([
                            TextEntry::make('no_variables')
                                ->hiddenLabel()
                                ->state(trans('pelican-provisioner::strings.no_variables'))
                                ->visible(fn (Get $get): bool => filled($get('egg_id')) && $get('variables') === []),
                            Repeater::make('variables')
                                ->label(trans('pelican-provisioner::strings.variables'))
                                ->hidden(fn (Get $get): bool => !filled($get('egg_id')) || $get('variables') === [])
                                ->grid(2)
                                ->columnSpanFull()
                                ->reorderable(false)
                                ->addable(false)
                                ->deletable(false)
                                ->default([])
                                ->schema([
                                    Hidden::make('env_variable'),
                                    StartupVariable::make('variable_value')
                                        ->variableName(fn (Get $get): ?string => $this->trustedVariable($get)?->name)
                                        ->variableDesc(fn (Get $get): ?string => $this->trustedVariable($get)?->description)
                                        ->variableEnv(fn (Get $get): ?string => $this->trustedVariable($get)?->env_variable)
                                        ->variableDefault(fn (Get $get): ?string => $this->trustedVariable($get)?->default_value)
                                        ->variableRules(fn (Get $get): array => $this->fieldRules($this->trustedVariable($get)))
                                        ->disabled(fn (Get $get): bool => !$this->trustedVariable($get)?->user_editable)
                                        // The user cannot correct a locked value. The service checks it and says that an administrator has to.
                                        ->validatedWhenNotDehydrated(false)
                                        // The field's number cast turns what was typed into a float, which cannot hold a long ID exactly.
                                        ->dehydrateStateUsing(fn (StartupVariable $component): mixed => $component->getRawState()),
                                ]),
                        ]),
                ])
                    ->columnSpanFull()
                    ->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                        <x-filament::button wire:click="save" wire:loading.attr="disabled">
                            {{ trans('pelican-provisioner::strings.create_server') }}
                        </x-filament::button>
                    BLADE))),
            ]);
    }

    protected function getHeaderWidgets(): array
    {
        return [
            QuotaOverview::class,
        ];
    }

    public function save(): void
    {
        try {
            // The egg list is empty then, so the form's own validation would blame the chosen egg.
            if (!app(SettingsRepository::class)->current()->createUsable) {
                throw new ProvisioningException(ProvisioningFailure::InvalidSettings);
            }

            $data = $this->form->getState();

            $server = app(ServerProvisioner::class)->create(
                name: $data['name'] ?? null,
                eggId: $data['egg_id'] ?? null,
                cpu: $data['cpu'] ?? null,
                memory: $data['memory'] ?? null,
                disk: $data['disk'] ?? null,
                variables: $data['variables'] ?? [],
                nodeId: $data['node_id'] ?? null,
            );

            $url = Console::getUrl(panel: 'server', tenant: $server);
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
        } catch (ProvisioningException $exception) {
            $text = $exception->failure === ProvisioningFailure::NoAllocation && $this->restrictsNodes()
                ? 'node_without_port'
                : $exception->failure->value;
            $body = trans('pelican-provisioner::strings.notifications.'.$text);

            if ($exception->failure->value === 'invalid_variables' && filled($exception->detail)) {
                $body .= ' '.$exception->detail;
            }

            Notification::make()
                ->title(trans('pelican-provisioner::strings.notifications.server_creation_failed'))
                ->body($body)
                ->danger()
                // The answer of a silent node can take half a minute, so the user may be looking elsewhere.
                ->duration($exception->failure === ProvisioningFailure::NoAnswer ? 'persistent' : 6000)
                ->send();
        } catch (ConnectionException) {
            Notification::make()
                ->title(trans('pelican-provisioner::strings.notifications.server_creation_failed'))
                ->body(trans('pelican-provisioner::strings.notifications.unknown_server_creation_error'))
                ->danger()
                ->send();
        }
    }

    private function resourceField(string $name, string $label, string $suffix): TextInput
    {
        return TextInput::make($name)
            ->label(trans('pelican-provisioner::strings.'.$label))
            ->helperText(fn (): string => trans('pelican-provisioner::strings.'.($this->isUnlimited($name) ? 'resource_help_unlimited' : 'resource_help')))
            ->required()
            ->integer()
            ->minValue(fn (): int => $this->bounds($name)['min'])
            ->maxValue(fn (): int => $this->bounds($name)['max'])
            ->suffix($suffix)
            ->live(onBlur: true)
            ->hint(fn ($state): string => $this->hint($name, $state));
    }

    /** @return array{min: int, max: int} */
    private function bounds(string $resource): array
    {
        $quota = $this->quota();
        $actor = user();

        if (!$quota instanceof Grant || !$actor instanceof User) {
            return ['min' => 1, 'max' => 0];
        }

        $usage = app(UsageQuery::class)->forOwner((int) $actor->id);
        $limit = match ($resource) {
            'cpu' => $quota->quota->cpu,
            'memory' => $quota->quota->memory,
            default => $quota->quota->disk,
        };
        $used = match ($resource) {
            'cpu' => $usage->cpu,
            'memory' => $usage->memory,
            default => $usage->disk,
        };
        $unlimited = match ($resource) {
            'cpu' => $usage->unlimitedCpuServers,
            'memory' => $usage->unlimitedMemoryServers,
            default => $usage->unlimitedDiskServers,
        };
        $maximum = app(QuotaPolicy::class)->maximum((int) $limit, $used, $unlimited);

        if ($maximum === null) {
            return ['min' => 0, 'max' => ResourceAmounts::ABSOLUTE_MAX];
        }

        return ['min' => 1, 'max' => $maximum];
    }

    private function isUnlimited(string $resource): bool
    {
        return $this->bounds($resource) === ['min' => 0, 'max' => ResourceAmounts::ABSOLUTE_MAX];
    }

    private function hint(string $resource, mixed $state): string
    {
        if ($this->isUnlimited($resource)) {
            return trans('pelican-provisioner::strings.unlimited');
        }

        $bounds = $this->bounds($resource);
        $typed = is_numeric($state) ? (int) $state : 0;

        return trans('pelican-provisioner::strings.widget.remaining', [
            'amount' => max(0, $bounds['max'] - $typed).($resource === 'cpu' ? '%' : ' '.$this->memorySuffix()),
        ]);
    }

    /** @return array<int|string, string> */
    private function eggOptions(): array
    {
        $this->loadEggs();

        return $this->eggOptionCache ?? [];
    }

    private function loadEggs(): void
    {
        if ($this->eggOptionCache !== null) {
            return;
        }

        $settings = app(SettingsRepository::class)->current();
        $quota = $this->quota();
        $choice = (new QuotaAllowlist())->eggs(
            $settings->allowAllEggs,
            $settings->allowedEggIds,
            $quota?->eggMode,
            $quota?->allowedEggIds,
            (bool) $quota?->allowAllEggs,
        );

        if (!$settings->createUsable || (!$choice->allowAll && $choice->ids === [])) {
            $this->eggOptionCache = [];

            return;
        }

        $query = Egg::query()->orderBy('name');

        if ($choice->allowAll && $choice->excludedIds !== []) {
            $query->whereNotIn('id', $choice->excludedIds);
        }

        if (!$choice->allowAll) {
            $query->whereIn('id', $choice->ids);
        }

        $eggs = $query->get(['id', 'name', 'description']);
        $options = [];

        foreach ($eggs as $egg) {
            $options[$egg->id] = (string) $egg->name;
            $this->eggDescriptions[(int) $egg->id] = is_string($egg->description) ? $egg->description : null;
        }

        $this->eggOptionCache = $options;
    }

    /** @return list<array{env_variable: string, variable_value: int|string|null}> */
    private function variableState(mixed $eggId): array
    {
        return array_values(array_map(
            fn (EggVariable $variable): array => [
                'env_variable' => $variable->env_variable,
                'variable_value' => $this->initialValue($variable),
            ],
            $this->trustedVariables($eggId),
        ));
    }

    /** Rows set this way skip the field's state casts, and a toggle shows every non-empty string as on, including "0". */
    private function initialValue(EggVariable $variable): int|string|null
    {
        $default = $variable->default_value;

        return $this->isToggle($variable) && filled($default)
            ? (int) filter_var($default, FILTER_VALIDATE_BOOLEAN)
            : $default;
    }

    /**
     * A toggle holds the number 1 or 0, which the rule "string" refuses. The service checks the stored text against every rule.
     *
     * @return list<string>
     */
    private function fieldRules(?EggVariable $variable): array
    {
        if ($variable === null) {
            return [];
        }

        return array_values($this->isToggle($variable) ? array_diff($variable->rules, ['string']) : $variable->rules);
    }

    /** Asks a separate field, because the one on the page would read its rules from here and never finish. */
    private function isToggle(EggVariable $variable): bool
    {
        return StartupVariable::make('variable_value')->variableRules($variable->rules)->getType() === StartupVariableType::Toggle;
    }

    private function trustedVariable(Get $get): ?EggVariable
    {
        $name = $get('env_variable');

        return is_string($name) ? ($this->trustedVariables($get('../../egg_id'))[$name] ?? null) : null;
    }

    /** @return array<string, EggVariable> The variables this user may see, for an egg this user may choose. */
    private function trustedVariables(mixed $eggId): array
    {
        $id = PositiveId::parse($eggId);

        if ($id === null || !array_key_exists($id, $this->eggOptions())) {
            return [];
        }

        return $this->trustedVariableCache[$id] ??= EggVariable::query()
            ->where('egg_id', $id)
            ->where('user_viewable', true)
            ->orderBy('sort')
            ->get(['id', 'egg_id', 'name', 'description', 'env_variable', 'default_value', 'user_viewable', 'user_editable', 'rules', 'sort'])
            ->keyBy('env_variable')
            ->all();
    }

    /** @return array<int, string> */
    private function nodeOptions(mixed $cpu, mixed $memory, mixed $disk): array
    {
        $quota = $this->quota();
        $settings = app(SettingsRepository::class)->current();

        if (!$quota instanceof Grant || !$settings->createUsable || !$this->restrictsNodes()) {
            return [];
        }

        $requested = $this->requestedAmounts($cpu, $memory, $disk);

        if ($requested === null) {
            return [];
        }

        $this->nodeCache ??= $this->allowedNodes($quota, $settings);

        return $this->nodeCache
            ->filter(fn (Node $node): bool => $node->isViable($requested->memory, $requested->disk, $requested->cpu))
            ->pluck('name', 'id')
            ->all();
    }

    /** @return Collection<int, Node> The nodes this user may choose, with or without room, and what their servers already take. */
    private function allowedNodes(Grant $quota, DeploymentSettings $settings): Collection
    {
        $allowlist = new QuotaAllowlist();
        $selected = QuotaAllowlist::ids($quota->allowedNodeIds);
        $nodes = Node::query()
            ->withSum('servers', 'memory')
            ->withSum('servers', 'disk')
            ->withSum('servers', 'cpu')
            ->where('maintenance_mode', false)
            ->where(fn (Builder $query): Builder => AccessMode::parse($quota->nodeMode) === AccessMode::Overwrite
                ? $query->whereIn('id', $selected)
                : $query->where('public', true)->orWhereIn('id', $selected))
            ->orderBy('name')
            ->get();

        // A node without servers has no sum, and isViable() would then query each of its three sums again.
        foreach ($nodes as $node) {
            $node->servers_sum_memory ??= 0;
            $node->servers_sum_disk ??= 0;
            $node->servers_sum_cpu ??= 0;
        }

        $tagged = $nodes
            ->filter(fn (Node $node): bool => $node->public && $allowlist->tagsAllow($settings->tags, (array) $node->tags))
            ->map(fn (Node $node): int => (int) $node->id)
            ->values()
            ->all();

        return $nodes->whereIn('id', $allowlist->nodes($tagged, $quota->nodeMode, $selected));
    }

    /** The node list is also empty while a size is missing or invalid. That field then has its own message. */
    private function noNodeHasRoom(mixed $cpu, mixed $memory, mixed $disk): bool
    {
        return $this->requestedAmounts($cpu, $memory, $disk) !== null && $this->nodeOptions($cpu, $memory, $disk) === [];
    }

    /** The list also drops a chosen node that is no longer allowed, or every node while a size is missing. A smaller size does not help then. */
    private function chosenNodeIsFull(mixed $nodeId, mixed $cpu, mixed $memory, mixed $disk): bool
    {
        $id = PositiveId::parse($nodeId);

        // nodeOptions() has to run before nodeCache is read, because it fills it.
        return $id !== null
            && !array_key_exists($id, $this->nodeOptions($cpu, $memory, $disk))
            && $this->nodeCache?->contains($id) === true;
    }

    private function requestedAmounts(mixed $cpu, mixed $memory, mixed $disk): ?ResourceAmounts
    {
        try {
            return new ResourceAmounts(
                ResourceAmountParser::parse($cpu),
                ResourceAmountParser::parse($memory),
                ResourceAmountParser::parse($disk),
            );
        } catch (InvalidResourceAmountException) {
            return null;
        }
    }

    private function restrictsNodes(): bool
    {
        $quota = $this->quota();

        return $quota instanceof Grant && AccessMode::parse($quota->nodeMode) !== null;
    }

    private function quota(): ?Grant
    {
        $actor = user();

        if (!$actor instanceof User) {
            return null;
        }

        return app(QuotaAccess::class)->grant((int) $actor->id);
    }

    private function memorySuffix(): string
    {
        return config('panel.use_binary_prefix') ? 'MiB' : 'MB';
    }
}
