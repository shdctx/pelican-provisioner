<?php

declare(strict_types=1);

namespace PelicanProvisioner;

use App\Contracts\Plugins\HasPluginSettings;
use App\Enums\PluginStatus;
use App\Models\Egg;
use App\Models\Plugin as PluginModel;
use App\Traits\EnvironmentWriterTrait;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Env;
use PelicanProvisioner\Domain\DefaultQuota;
use PelicanProvisioner\Domain\InvalidResourceAmountException;
use PelicanProvisioner\Domain\InvalidSettingsException;
use PelicanProvisioner\Domain\ResourceAmounts;
use PelicanProvisioner\Domain\SettingsSanitizer;
use Throwable;

/**
 * Settings are written to the environment and then reported with a notification. saveSettings must not throw: the panel swallows the exception, so the admin would never learn that nothing was saved.
 */
class PelicanProvisionerPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'pelican-provisioner';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title()->toString();

        if ($panel->hasCachedComponents() && $this->isMissingFrom($panel, $id)) {
            $panel->clearCachedComponents();
        }

        $panel->discoverPages(plugin_path($this->getId(), "src/Filament/$id/Pages"), "PelicanProvisioner\\Filament\\$id\\Pages");
        $panel->discoverResources(plugin_path($this->getId(), "src/Filament/$id/Resources"), "PelicanProvisioner\\Filament\\$id\\Resources");
        $panel->discoverWidgets(plugin_path($this->getId(), "src/Filament/$id/Widgets"), "PelicanProvisioner\\Filament\\$id\\Widgets");
    }

    public function boot(Panel $panel): void {}

    /** @return array<string, mixed> */
    public function getSettingsFormData(): array
    {
        /** @var array<string, mixed> $config */
        $config = is_array(config('pelican-provisioner')) ? config('pelican-provisioner') : [];
        $sanitizer = new SettingsSanitizer();
        $settings = $sanitizer->fromConfig($config);

        if (!$settings->createUsable) {
            Notification::make()
                ->title(trans('pelican-provisioner::strings.notifications.settings_invalid_stored'))
                ->danger()
                ->persistent()
                ->send();
        }

        if ($settings->defaultQuotaInvalid) {
            Notification::make()
                ->title(trans('pelican-provisioner::strings.notifications.default_quota_invalid_stored'))
                ->danger()
                ->persistent()
                ->send();
        }

        return [
            'database_limit' => $sanitizer->natural($config['database_limit'] ?? null) ?? 0,
            'allocation_limit' => $sanitizer->natural($config['allocation_limit'] ?? null) ?? 0,
            'backup_limit' => $sanitizer->natural($config['backup_limit'] ?? null) ?? 0,
            'subdomain_limit' => $sanitizer->natural($config['subdomain_limit'] ?? null) ?? 0,
            'can_users_update_servers' => $settings->usersCanUpdate,
            'can_users_delete_servers' => $settings->usersCanDelete,
            'deployment_tags' => $sanitizer->displayList($config['deployment_tags'] ?? ''),
            'deployment_ports' => $sanitizer->displayList($config['deployment_ports'] ?? ''),
            'allow_all_eggs' => $settings->allowAllEggs,
            // One id that is no longer an option would make the form refuse the whole selection.
            'allowed_eggs' => Egg::query()->whereIn('id', $settings->allowedEggIds)->pluck('id')->all(),
            // The form refuses more than ABSOLUTE_MAX, and older versions could save it.
            'default_cpu' => $sanitizer->natural($settings->defaultQuota?->cpu),
            'default_memory' => $sanitizer->natural($settings->defaultQuota?->memory),
            'default_disk' => $sanitizer->natural($settings->defaultQuota?->disk),
            'default_server_limit' => $sanitizer->natural($settings->defaultQuota?->serverLimit),
        ];
    }

    /** @return array<int, Section> */
    public function getSettingsForm(): array
    {
        return [
            Section::make(trans('pelican-provisioner::strings.settings.limits'))
                ->description(trans('pelican-provisioner::strings.settings.limits_help'))
                ->columns(fn (): int => $this->hasSubdomainsPlugin() ? 4 : 3)
                ->schema([
                    $this->limitField('database_limit', 'settings.database_limit'),
                    $this->limitField('allocation_limit', 'settings.allocation_limit', 'settings.allocation_limit_help'),
                    $this->limitField('backup_limit', 'settings.backup_limit'),
                    $this->limitField('subdomain_limit', 'settings.subdomain_limit')
                        ->visible(fn (): bool => $this->hasSubdomainsPlugin()),
                ]),
            Section::make(trans('pelican-provisioner::strings.settings.default_quota'))
                ->description(trans('pelican-provisioner::strings.settings.default_quota_help'))
                ->columns(4)
                ->schema([
                    $this->defaultQuotaField('default_cpu', 'cpu', '%'),
                    $this->defaultQuotaField('default_memory', 'memory', config('panel.use_binary_prefix') ? 'MiB' : 'MB'),
                    $this->defaultQuotaField('default_disk', 'disk', config('panel.use_binary_prefix') ? 'MiB' : 'MB'),
                    $this->defaultQuotaField('default_server_limit', 'server_limit'),
                ]),
            Section::make(trans('pelican-provisioner::strings.settings.permissions'))
                ->columns()
                ->schema([
                    Toggle::make('can_users_update_servers')
                        ->label(trans('pelican-provisioner::strings.settings.can_update'))
                        ->helperText(trans('pelican-provisioner::strings.settings.can_update_help'))
                        ->inline(false),
                    Toggle::make('can_users_delete_servers')
                        ->label(trans('pelican-provisioner::strings.settings.can_delete'))
                        ->helperText(trans('pelican-provisioner::strings.settings.can_delete_help'))
                        ->inline(false),
                ]),
            Section::make(trans('pelican-provisioner::strings.settings.deployment'))
                ->columns()
                ->schema([
                    TagsInput::make('deployment_tags')
                        ->label(trans('pelican-provisioner::strings.settings.tags'))
                        ->helperText(trans('pelican-provisioner::strings.settings.tags_help'))
                        ->splitKeys(['Tab', ','])
                        ->rules([self::listRule('deployment_tags')])
                        ->columnSpanFull(),
                    TagsInput::make('deployment_ports')
                        ->label(trans('pelican-provisioner::strings.settings.ports'))
                        ->placeholder('25565-25575')
                        ->helperText(trans('pelican-provisioner::strings.settings.ports_help'))
                        ->splitKeys(['Tab', ','])
                        ->rules([self::listRule('deployment_ports')])
                        ->columnSpanFull(),
                    Toggle::make('allow_all_eggs')
                        ->label(trans('pelican-provisioner::strings.settings.allow_all_eggs'))
                        ->helperText(trans('pelican-provisioner::strings.settings.allow_all_eggs_help'))
                        ->inline(false)
                        ->columnSpanFull(),
                    Select::make('allowed_eggs')
                        ->label(trans('pelican-provisioner::strings.settings.eggs'))
                        ->helperText(trans('pelican-provisioner::strings.settings.eggs_help'))
                        ->options(fn (): array => Egg::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->multiple()
                        ->maxItems(SettingsSanitizer::EGG_LIMIT)
                        ->preload(false)
                        ->columnSpanFull(),
                ]),
        ];
    }

    /** @param array<mixed, mixed> $data */
    public function saveSettings(array $data): void
    {
        /** @var array<string, mixed> $stored */
        $stored = is_array(config('pelican-provisioner')) ? config('pelican-provisioner') : [];

        try {
            $environment = (new SettingsSanitizer())->toEnvironment($data, $this->hasSubdomainsPlugin(), $stored);
            $this->writeToEnvironment($environment);
        } catch (InvalidSettingsException) {
            Notification::make()
                ->title(trans('pelican-provisioner::strings.notifications.settings_invalid'))
                ->body(trans('pelican-provisioner::strings.notifications.settings_not_written'))
                ->danger()
                ->persistent()
                ->send();

            return;
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title(trans('pelican-provisioner::strings.notifications.settings_invalid'))
                ->body(trans('pelican-provisioner::strings.notifications.settings_write_failed'))
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $overridden = $this->overriddenVariables($environment);

        if ($overridden !== []) {
            Notification::make()
                ->title(trans('pelican-provisioner::strings.notifications.settings_overridden'))
                ->body(trans('pelican-provisioner::strings.notifications.settings_overridden_help', ['variables' => implode(', ', $overridden)]))
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        Notification::make()
            ->title(trans('pelican-provisioner::strings.notifications.settings_saved'))
            ->success()
            ->send();
    }

    /**
     * The panel image caches the components of every plugin when it starts. Enabling this plugin afterwards leaves its pages out of that cache, and discovery then adds nothing until the next start.
     */
    private function isMissingFrom(Panel $panel, string $id): bool
    {
        $pages = [];
        $resources = [];
        $panel->discoverComponents(Page::class, $pages, plugin_path($this->getId(), "src/Filament/$id/Pages"), "PelicanProvisioner\\Filament\\$id\\Pages");
        $panel->discoverComponents(Resource::class, $resources, plugin_path($this->getId(), "src/Filament/$id/Resources"), "PelicanProvisioner\\Filament\\$id\\Resources");

        return array_diff($pages, $panel->getPages()) !== [] || array_diff($resources, $panel->getResources()) !== [];
    }

    /**
     * Variables of the server environment win over the environment file. The repository that loaded the file refuses to write exactly those, so writing back the current value tells the two apart and changes nothing. Comparing with the file instead would be wrong right after another request saved it.
     *
     * @param  array<string, string>  $saved
     * @return list<string>
     */
    private function overriddenVariables(array $saved): array
    {
        $repository = Env::getRepository();

        return array_keys(array_filter($saved, function (string $value, string $name) use ($repository): bool {
            $active = $repository->get($name);

            return $active !== null && $active !== $value && !$repository->set($name, $active);
        }, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * saveSettings refuses the same values, but by then the dialog is closed and every edit is lost.
     *
     * @param  'deployment_tags'|'deployment_ports'  $name
     */
    private static function listRule(string $name): Closure
    {
        return fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($name): void {
            $error = (new SettingsSanitizer())->listError($name, $value, (array) config('pelican-provisioner'));

            if ($error !== null) {
                $fail(trans('pelican-provisioner::strings.settings.'.($error === 'repair' ? 'list_unreadable' : $name.'_invalid')));
            }
        };
    }

    private function defaultQuotaField(string $name, string $label, ?string $suffix = null): TextInput
    {
        $fields = ['default_cpu', 'default_memory', 'default_disk', 'default_server_limit'];
        $field = TextInput::make($name)
            ->label(trans('pelican-provisioner::strings.'.$label))
            ->helperText(trans($name === 'default_server_limit'
                ? 'pelican-provisioner::strings.hint_server_limit'
                : 'pelican-provisioner::strings.settings.default_quota_finite'))
            ->requiredWith(array_values(array_diff($fields, [$name])))
            ->validationMessages(['required_with' => trans('pelican-provisioner::strings.settings.default_quota_incomplete')])
            ->rules([
                fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($fields, $name): void {
                    try {
                        // The other three get a valid amount, so only this field is judged.
                        DefaultQuota::parse([$name => $value] + array_fill_keys($fields, '1'));

                        // Reading a stored amount may allow more than the form does.
                        if ((int) $value > ResourceAmounts::ABSOLUTE_MAX) {
                            throw new InvalidResourceAmountException();
                        }
                    } catch (InvalidResourceAmountException) {
                        $fail(trans('pelican-provisioner::strings.settings.default_quota_amount', [
                            'min' => $name === 'default_server_limit' ? 0 : 1,
                            'max' => ResourceAmounts::ABSOLUTE_MAX,
                        ]));
                    }
                },
            ]);

        if ($suffix !== null) {
            $field->suffix($suffix);
        }

        return $field;
    }

    private function limitField(string $name, string $label, string $help = 'hint_feature_limit'): TextInput
    {
        return TextInput::make($name)
            ->label(trans('pelican-provisioner::strings.'.$label))
            ->helperText(trans('pelican-provisioner::strings.'.$help))
            ->required()
            ->integer()
            ->minValue(0)
            ->maxValue(ResourceAmounts::ABSOLUTE_MAX);
    }

    private function hasSubdomainsPlugin(): bool
    {
        $subdomains = PluginModel::query()->find('subdomains', ['id', 'status']);

        return $subdomains instanceof PluginModel && $subdomains->status === PluginStatus::Enabled;
    }
}
