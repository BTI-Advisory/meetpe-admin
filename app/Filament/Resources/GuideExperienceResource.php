<?php

namespace App\Filament\Resources;

use App\Enums\GuideExperienceStatusEnum;
use App\Filament\Resources\GuideExperienceResource\Actions\RenewSlotsAction;
use App\Filament\Resources\GuideExperienceResource\Pages;
use App\Services\PlanningRenewalService;
use App\Filament\Resources\GuideResource;
use App\Models\GuideExperience;
use App\Models\Question;
use App\Models\QuestionChoice;
use App\Models\Responses;
use App\Models\User;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Section as FormSection;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Forms\Get;
use App\Filament\Infolist\Components\PhotoCarouselEntry;
use Filament\Infolists\Components\Grid;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use App\Notifications\MakeExperienceNonComplete;
use App\Notifications\YourExperienceIsValid;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Actions\ViewAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;

class GuideExperienceResource extends Resource
{
    /** Nombre d'expériences affichées dans la section « Nos coups de cœur » de l'app (HomeController::LIMIT côté API). */
    private const HOME_FEATURED_LIMIT = 8;

    protected static ?string $model = GuideExperience::class;
    protected static ?string $navigationIcon = 'heroicon-o-map';
    protected static ?string $navigationLabel = 'Expériences';
    protected static ?string $navigationGroup = 'Expériences';
    protected static ?int $navigationSort = 1;
    protected static ?string $modelLabel = 'expérience';
    protected static ?string $pluralModelLabel = 'expériences';

    public static function getGloballySearchableAttributes(): array
    {
        return ['title', 'ville', 'user.name'];
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return [
            'Guide'  => $record->user?->name,
            'Ville'  => $record->ville ?? '—',
            'Statut' => $record->status,
        ];
    }

    public static function form(Form $form): Form
    {
        return $form->schema([

            // ── Photos ───────────────────────────────────────────────────────
            FormSection::make('Photos')->schema([
                FileUpload::make('photo_principal')
                    ->label('Photo principale (obligatoire)')
                    ->image()
                    ->disk('s3')
                    ->directory('experience_photos')
                    ->visibility('public')
                    ->required()
                    ->maxSize(20480)
                    ->imagePreviewHeight('200')
                    ->columnSpanFull(),
                FileUpload::make('photo_image_0')
                    ->label('Photo 2')
                    ->image()
                    ->disk('s3')
                    ->directory('experience_photos')
                    ->visibility('public')
                    ->deletable()
                    ->maxSize(20480)
                    ->imagePreviewHeight('140'),
                FileUpload::make('photo_image_1')
                    ->label('Photo 3')
                    ->image()
                    ->disk('s3')
                    ->directory('experience_photos')
                    ->visibility('public')
                    ->deletable()
                    ->maxSize(20480)
                    ->imagePreviewHeight('140'),
                FileUpload::make('photo_image_2')
                    ->label('Photo 4')
                    ->image()
                    ->disk('s3')
                    ->directory('experience_photos')
                    ->visibility('public')
                    ->deletable()
                    ->maxSize(20480)
                    ->imagePreviewHeight('140'),
                FileUpload::make('photo_image_3')
                    ->label('Photo 5')
                    ->image()
                    ->disk('s3')
                    ->directory('experience_photos')
                    ->visibility('public')
                    ->deletable()
                    ->maxSize(20480)
                    ->imagePreviewHeight('140'),
                FileUpload::make('photo_image_4')
                    ->label('Photo 6')
                    ->image()
                    ->disk('s3')
                    ->directory('experience_photos')
                    ->visibility('public')
                    ->deletable()
                    ->maxSize(20480)
                    ->imagePreviewHeight('140'),
            ])->columns(3),

            // ── Informations principales ──────────────────────────────────────
            FormSection::make('Informations')->schema([
                TextInput::make('title')
                    ->label('Titre (FR)')
                    ->required()
                    ->maxLength(255),
                TextInput::make('duree')
                    ->label('Durée')
                    ->placeholder('ex : 2h, 1 journée')
                    ->maxLength(50),
                Textarea::make('description')
                    ->label('Description (FR)')
                    ->rows(4)
                    ->columnSpanFull(),
                TextInput::make('prix_par_voyageur')
                    ->label('Prix / voyageur')
                    ->numeric()
                    ->suffix('€'),
                TextInput::make('nombre_des_voyageur')
                    ->label('Nb. voyageurs max')
                    ->numeric(),
            ])->columns(2),

            // ── Groupe privé ─────────────────────────────────────────────────
            FormSection::make('Groupe privé')->schema([
                Toggle::make('support_group_prive')
                    ->label('Réservation de groupe privé disponible')
                    ->default(false)
                    ->live()
                    ->columnSpanFull(),
                TextInput::make('price_group_prive')
                    ->label('Prix par groupe')
                    ->numeric()
                    ->suffix('€')
                    ->visible(fn (Get $get) => (bool) $get('support_group_prive')),
                TextInput::make('max_group_size')
                    ->label('Nb. max de personnes par groupe')
                    ->numeric()
                    ->visible(fn (Get $get) => (bool) $get('support_group_prive')),
            ])->columns(2),

            // ── Adresse ──────────────────────────────────────────────────────
            FormSection::make('Adresse')->schema([
                TextInput::make('address_search')
                    ->label('Rechercher une adresse')
                    ->placeholder('Tapez une adresse pour auto-complétion...')
                    ->dehydrated(false)
                    ->columnSpanFull()
                    ->extraAttributes([
                        'x-data' => "addressAutocomplete({rue:'addresse', ville:'ville', codePostal:'code_postale', pays:'country', lat:'lat', lng:'lang'})",
                    ]),
                TextInput::make('addresse')->label('Adresse'),
                TextInput::make('ville')->label('Ville'),
                TextInput::make('code_postale')->label('Code postal'),
                TextInput::make('country')->label('Pays'),
                Hidden::make('lat'),
                Hidden::make('lang'),
            ])->columns(2),

            // ── Questions / Réponses ─────────────────────────────────────────
            FormSection::make('Questions / Réponses')->schema(function () {
                return Question::where('contexts', 'like', '%experience%')
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($question) => Select::make('response_q_' . $question->id)
                        ->label($question->question_text)
                        ->multiple()
                        ->searchable()
                        ->options(
                            QuestionChoice::where('question_id', $question->id)
                                ->orderBy('order_index')
                                ->pluck('choice_txt', 'id')
                                ->toArray()
                        )
                    )->toArray();
            })->columns(2),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Section::make('Expérience')->schema([
                Grid::make(2)->schema([
                    PhotoCarouselEntry::make('photos_carousel')
                        ->label('Photos')
                        ->columnSpanFull(),
                    TextEntry::make('title')->label('Titre'),
                    TextEntry::make('featured_at')
                        ->label('Coup de cœur depuis')
                        ->dateTime('d/m/Y H:i')
                        ->placeholder('Non'),
                    TextEntry::make('status')->label('Statut')->badge()
                        ->color(fn (string $state): string => match ($state) {
                            GuideExperienceStatusEnum::ONLINE->value          => 'success',
                            GuideExperienceStatusEnum::VERFICATION->value     => 'warning',
                            GuideExperienceStatusEnum::TO_BE_COMPLETED->value => 'warning',
                            GuideExperienceStatusEnum::REFUSED->value         => 'danger',
                            GuideExperienceStatusEnum::DOCUMENT->value        => 'info',
                            GuideExperienceStatusEnum::OFFLINE->value         => 'gray',
                            GuideExperienceStatusEnum::ARCHIVED->value        => 'gray',
                            GuideExperienceStatusEnum::DELETED->value         => 'danger',
                            default => 'gray',
                        }),
                    TextEntry::make('categorie')
                        ->label('Catégories')
                        ->state(fn ($record) =>
                            DB::table('responses')
                                ->join('question_choices', 'responses.choice_id', '=', 'question_choices.id')
                                ->where('responses.entity', 'experience')
                                ->where('responses.entity_id', $record->id)
                                ->where('question_choices.question_id', 5)
                                ->pluck('question_choices.choice_txt')
                                ->join(', ') ?: '—'
                        )
                        ->placeholder('—'),
                    TextEntry::make('languages')
                        ->label('Langues')
                        ->state(fn ($record) =>
                            DB::table('responses')
                                ->join('question_choices', 'responses.choice_id', '=', 'question_choices.id')
                                ->where('responses.entity', 'experience')
                                ->where('responses.entity_id', $record->id)
                                ->where('question_choices.question_id', 6)
                                ->pluck('question_choices.choice_txt')
                                ->join(', ') ?: '—'
                        )
                        ->placeholder('—'),
                    TextEntry::make('prix_par_voyageur')->label('Prix / voyageur')->money('EUR', divideBy: 1),
                    TextEntry::make('description')->label('Description')->columnSpanFull(),
                    TextEntry::make('ville')->label('Ville'),
                    TextEntry::make('country')->label('Pays'),
                    TextEntry::make('addresse')->label('Adresse'),
                    TextEntry::make('code_postale')->label('Code postal'),
                    TextEntry::make('duree')->label('Durée'),
                    TextEntry::make('nombre_des_voyageur')->label('Nb. voyageurs max'),
                ]),
            ]),

            Section::make('Guide')->schema([
                Grid::make(3)->schema([
                    TextEntry::make('user.name')->label('Nom')
                        ->url(fn ($record) => $record->user_id ? GuideResource::getUrl('view', ['record' => $record->user_id]) : null),
                    TextEntry::make('user.email')->label('Email')->copyable(),
                    TextEntry::make('user.phone_number')->label('Téléphone'),
                ]),
            ]),

            Section::make('Options')->schema([
                Grid::make(3)->schema([
                    TextEntry::make('support_group_prive')->label('Groupe privé')
                        ->state(fn ($record) => $record->support_group_prive ? 'Oui' : 'Non'),
                    TextEntry::make('price_group_prive')->label('Prix groupe privé')->money('EUR', divideBy: 1)
                        ->visible(fn ($record) => (bool) $record->support_group_prive),
                    TextEntry::make('min_group_size_prive')->label('Groupe min')
                        ->visible(fn ($record) => (bool) $record->support_group_prive),
                    TextEntry::make('max_group_size')->label('Groupe max')
                        ->visible(fn ($record) => (bool) $record->support_group_prive),
                    TextEntry::make('discount_kids_between_2_and_12')->label('Réduction enfants')
                        ->state(fn ($record) => $record->discount_kids_between_2_and_12 ? 'Oui (−30%)' : 'Non'),
                ]),
            ]),

            Section::make('Conditions de participation')
                ->schema([
                    Grid::make(3)->schema([
                        TextEntry::make('conditions.difficulty')
                            ->label('Difficulté')
                            ->placeholder('—'),
                        TextEntry::make('conditions.pmr_accessible')
                            ->label('Accessible PMR')
                            ->state(fn ($record) => match($record->conditions?->pmr_accessible) {
                                1, true, '1' => 'Oui',
                                0, false, '0' => 'Non',
                                default => '—',
                            }),
                        TextEntry::make('conditions.equipment_included')
                            ->label('Équipement fourni')
                            ->state(fn ($record) => match($record->conditions?->equipment_included) {
                                1, true, '1' => 'Oui',
                                0, false, '0' => 'Non',
                                default => '—',
                            }),
                        TextEntry::make('conditions.outfit_required')
                            ->label('Tenue requise')
                            ->placeholder('—'),
                        TextEntry::make('conditions.meal_included')
                            ->label('Repas inclus')
                            ->state(fn ($record) => match($record->conditions?->meal_included) {
                                1, true, '1' => 'Oui',
                                0, false, '0' => 'Non',
                                default => '—',
                            }),
                    ]),
                ])
                ->visible(fn ($record) => $record->conditions !== null),

            Section::make('Options payantes')
                ->schema([
                    RepeatableEntry::make('paidOptions')
                        ->label('')
                        ->schema([
                            TextEntry::make('title')->label('Titre'),
                            TextEntry::make('price_per_person')
                                ->label('Prix / personne')
                                ->money('EUR', divideBy: 1),
                            TextEntry::make('description')
                                ->label('Description')
                                ->placeholder('—')
                                ->columnSpanFull(),
                            TextEntry::make('is_available')
                                ->label('Disponible')
                                ->state(fn ($record) => $record->is_available ? 'Oui' : 'Non')
                                ->badge()
                                ->color(fn ($state) => $state === 'Oui' ? 'success' : 'danger'),
                        ])
                        ->columns(2),
                ])
                ->visible(fn ($record) => $record->paidOptions->isNotEmpty()),

            Section::make('À apporter')
                ->schema([
                    RepeatableEntry::make('toBring')
                        ->label('')
                        ->schema([
                            TextEntry::make('content')->label('')->columnSpanFull(),
                        ])
                        ->columns(1),
                ])
                ->visible(fn ($record) => $record->toBring->isNotEmpty()),

            Section::make('Bon à savoir')
                ->schema([
                    RepeatableEntry::make('goodToKnow')
                        ->label('')
                        ->schema([
                            TextEntry::make('content')->label('')->columnSpanFull(),
                        ])
                        ->columns(1),
                ])
                ->visible(fn ($record) => $record->goodToKnow->isNotEmpty()),

            Section::make('Note de refus / correction')
                ->schema([
                    TextEntry::make('raison')->label('Raison')->placeholder('—')->columnSpanFull(),
                ])
                ->visible(fn ($record) => !empty($record->raison)),

            Section::make('Réponses au questionnaire')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->collapsible()
                ->schema([
                    RepeatableEntry::make('questionnaire_experience')
                        ->label('')
                        ->getStateUsing(function ($record) {
                            return DB::table('responses')
                                ->join('question_choices', 'responses.choice_id', '=', 'question_choices.id')
                                ->join('questions', 'question_choices.question_id', '=', 'questions.id')
                                ->where('responses.entity', 'experience')
                                ->where('responses.entity_id', $record->id)
                                ->select('questions.id as question_id', 'questions.question_text as question', 'question_choices.choice_txt as reponse')
                                ->orderBy('questions.id')
                                ->get()
                                ->groupBy('question')
                                ->map(fn ($rows, $question) => [
                                    'question' => $question,
                                    'reponses' => $rows->pluck('reponse')->toArray(),
                                ])
                                ->values()
                                ->toArray();
                        })
                        ->schema([
                            TextEntry::make('question')->label('Question'),
                            TextEntry::make('reponses')->label('Réponse(s)')->badge()->color('info')->separator(','),
                        ])
                        ->columns(2)
                        ->placeholder('Aucune réponse enregistrée'),
                ]),

            Section::make('Calendrier & Disponibilités')
                ->icon('heroicon-o-calendar-days')
                ->collapsible()
                ->schema([
                    Grid::make(3)->schema([
                        TextEntry::make('renewal_mode')
                            ->label('Rythme des créneaux')
                            ->state(fn ($record) => PlanningRenewalService::MODE_LABELS[$record->renewal_mode ?: PlanningRenewalService::MODE_NONE] ?? $record->renewal_mode)
                            ->badge()
                            ->color(fn ($record) => ($record->renewal_mode ?: PlanningRenewalService::MODE_NONE) === PlanningRenewalService::MODE_NONE ? 'gray' : 'info'),
                        TextEntry::make('season_months')
                            ->label('Saison')
                            ->state(fn ($record) => $record->renewal_mode === PlanningRenewalService::MODE_SEASONAL && $record->season_months
                                ? collect($record->season_months)->map(fn ($m) => PlanningRenewalService::MONTHS[(int) $m] ?? $m)->implode(', ')
                                : '—'),
                        TextEntry::make('auto_slots_until')
                            ->label('Créneaux automatiques jusqu\'au')
                            ->state(fn ($record) => ($d = \App\Models\ExperiencePlannings::where('experience_id', $record->id)->where('is_auto', true)->max('start_date'))
                                ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y')
                                : '—'),
                    ]),
                    \Filament\Infolists\Components\View::make('filament.infolists.experience-calendar'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->query(
                GuideExperience::with(['photoprincipal', 'user'])
            )
            ->columns([
                ImageColumn::make('photoprincipal.photo_url')
                    ->label('')
                    ->circular()
                    ->defaultImageUrl(fn () => asset('img/logo-ct-dark.png'))
                    ->width(48)
                    ->height(48),

                TextColumn::make('title')
                    ->label('Titre')
                    ->searchable()
                    ->sortable()
                    ->limit(35)
                    ->tooltip(fn ($record) => $record->title)
                    ->url(fn ($record) => GuideExperienceResource::getUrl('view', ['record' => $record->id])),

                TextColumn::make('user.name')
                    ->label('Guide')
                    ->searchable()
                    ->sortable()
                    ->url(fn ($record) => $record->user_id ? GuideResource::getUrl('view', ['record' => $record->user_id]) : null),

                TextColumn::make('ville')
                    ->label('Ville')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('categorie')
                    ->label('Catégories')
                    ->state(fn ($record) =>
                        DB::table('responses')
                            ->join('question_choices', 'responses.choice_id', '=', 'question_choices.id')
                            ->where('responses.entity', 'experience')
                            ->where('responses.entity_id', $record->id)
                            ->where('question_choices.question_id', 5)
                            ->pluck('question_choices.choice_txt')
                            ->join(', ') ?: '—'
                    )
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('languages')
                    ->label('Langues')
                    ->state(fn ($record) =>
                        DB::table('responses')
                            ->join('question_choices', 'responses.choice_id', '=', 'question_choices.id')
                            ->where('responses.entity', 'experience')
                            ->where('responses.entity_id', $record->id)
                            ->where('question_choices.question_id', 6)
                            ->pluck('question_choices.choice_txt')
                            ->join(', ') ?: '—'
                    )
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('prix_par_voyageur')
                    ->label('Prix')
                    ->money('EUR', divideBy: 1)
                    ->sortable()
                    ->placeholder('—'),

                TextColumn::make('status')
                    ->label('Statut')
                    ->badge()
                    ->sortable()
                    ->color(function ($state) {
                        \Log::info('status_color_debug', ['state' => $state, 'type' => gettype($state)]);
                        $map = [
                            GuideExperienceStatusEnum::ONLINE->value          => 'success',
                            GuideExperienceStatusEnum::VERFICATION->value     => 'warning',
                            GuideExperienceStatusEnum::TO_BE_COMPLETED->value => 'warning',
                            GuideExperienceStatusEnum::REFUSED->value         => 'danger',
                            GuideExperienceStatusEnum::DOCUMENT->value        => 'info',
                            GuideExperienceStatusEnum::OFFLINE->value         => 'gray',
                            GuideExperienceStatusEnum::ARCHIVED->value        => 'gray',
                            GuideExperienceStatusEnum::DELETED->value         => 'danger',
                        ];
                        $key = is_object($state) ? $state->value : (string) $state;
                        return $map[$key] ?? 'gray';
                    }),

                // Section « Nos coups de cœur » de la home de l'app : seules les expériences en ligne peuvent y figurer
                ToggleColumn::make('is_featured')
                    ->label('Coup de cœur')
                    ->sortable()
                    ->disabled(fn ($record) => ($record->getAttributes()['status'] ?? null) !== GuideExperienceStatusEnum::ONLINE->value)
                    ->tooltip(fn ($record) => ($record->getAttributes()['status'] ?? null) !== GuideExperienceStatusEnum::ONLINE->value
                        ? 'Seules les expériences en ligne peuvent être en coup de cœur'
                        : null)
                    ->afterStateUpdated(function ($record, $state) {
                        $count = GuideExperience::where('is_featured', true)->count();
                        Notification::make()
                            ->title($state ? 'Expérience ajoutée aux coups de cœur' : 'Expérience retirée des coups de cœur')
                            ->body($count > self::HOME_FEATURED_LIMIT
                                ? "{$count} expériences sont en coup de cœur : l'app n'affiche que les " . self::HOME_FEATURED_LIMIT . ' plus récemment ajoutées.'
                                : "{$count} expérience(s) en coup de cœur.")
                            ->color($count > self::HOME_FEATURED_LIMIT ? 'warning' : 'success')
                            ->send();
                    }),

                TextColumn::make('raison')
                    ->label('Raison')
                    ->limit(40)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('renewal_mode')
                    ->label('Rythme')
                    ->formatStateUsing(fn ($state) => PlanningRenewalService::MODE_LABELS[$state ?: PlanningRenewalService::MODE_NONE] ?? $state)
                    ->badge()
                    ->color(fn ($state) => ($state ?: PlanningRenewalService::MODE_NONE) === PlanningRenewalService::MODE_NONE ? 'gray' : 'info')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Créée le')
                    ->date('d/m/Y')
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_featured')
                    ->label('Coup de cœur'),

                SelectFilter::make('renewal_mode')
                    ->label('Rythme des créneaux')
                    ->options(PlanningRenewalService::MODE_LABELS),

                SelectFilter::make('status')
                    ->label('Statut')
                    ->options(collect(GuideExperienceStatusEnum::cases())
                        ->mapWithKeys(fn ($e) => [$e->value => ucfirst($e->value)])
                        ->toArray()
                    ),

                SelectFilter::make('categorie')
                    ->label('Catégorie')
                    ->searchable()
                    ->options(function () {
                        $question = Question::where('question_key', 'voyageur_experiences')->first();
                        if (! $question) return [];
                        return QuestionChoice::where('question_id', $question->id)
                            ->pluck('choice_txt', 'id')
                            ->toArray();
                    })
                    ->query(function (Builder $query, array $data) {
                        if (empty($data['value'])) return;
                        $responseIds = Responses::where('choice_id', (int) $data['value'])->pluck('id');
                        if ($responseIds->isEmpty()) return;
                        $query->where(function ($q) use ($responseIds) {
                            foreach ($responseIds as $rId) {
                                $q->orWhereRaw('FIND_IN_SET(?, categorie)', [$rId]);
                            }
                        });
                    }),

                Filter::make('ville')
                    ->label('Ville')
                    ->form([
                        TextInput::make('ville')->label('Ville'),
                    ])
                    ->query(function (Builder $query, array $data) {
                        if (!empty($data['ville'])) {
                            $query->where('ville', 'like', '%' . $data['ville'] . '%');
                        }
                    }),

                Filter::make('prix')
                    ->label('Prix')
                    ->form([
                        TextInput::make('prix_min')->label('Prix min (€)')->numeric(),
                        TextInput::make('prix_max')->label('Prix max (€)')->numeric(),
                    ])
                    ->query(function (Builder $query, array $data) {
                        $query
                            ->when($data['prix_min'] ?? null, fn ($q) => $q->where('prix_par_voyageur', '>=', (float)$data['prix_min']))
                            ->when($data['prix_max'] ?? null, fn ($q) => $q->where('prix_par_voyageur', '<=', (float)$data['prix_max']));
                    }),
            ])
            ->actions([
                ViewAction::make()->label('Détail'),
                EditAction::make()->label('Modifier'),
                ActionGroup::make([
                    Action::make('accepter')
                        ->label('Mettre en ligne')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading('Mettre cette expérience en ligne ?')
                        ->visible(fn ($record) => $record->status !== GuideExperienceStatusEnum::ONLINE->value
                            && $record->status !== GuideExperienceStatusEnum::DELETED->value)
                        ->action(function ($record) {
                            $record->status = GuideExperienceStatusEnum::ONLINE->value;
                            $record->save();
                            $user = User::find($record->user_id);
                            if ($user) {
                                App::setLocale($user->device_language ?? 'fr');
                                $user->notify(new YourExperienceIsValid(
                                    $user->fcm_token,
                                    $record->getTitleForLocale($user->device_language ?? 'fr')
                                ));
                            }
                            Notification::make()->title('Expérience mise en ligne')->success()->send();
                        }),

                    Action::make('refuser')
                        ->label('Refuser')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Refuser cette expérience ?')
                        ->visible(fn ($record) => $record->status !== GuideExperienceStatusEnum::REFUSED->value
                            && $record->status !== GuideExperienceStatusEnum::DELETED->value)
                        ->action(function ($record) {
                            $record->status = GuideExperienceStatusEnum::REFUSED->value;
                            $record->save();
                            Notification::make()->title('Expérience refusée')->danger()->send();
                        }),

                    Action::make('a_completer')
                        ->label('À compléter')
                        ->icon('heroicon-o-chat-bubble-left-ellipsis')
                        ->color('warning')
                        ->form([
                            Textarea::make('raison')
                                ->label('Raison à communiquer au guide')
                                ->required()
                                ->rows(4),
                        ])
                        ->visible(fn ($record) => $record->status !== GuideExperienceStatusEnum::DELETED->value)
                        ->action(function ($record, array $data) {
                            $record->raison = $data['raison'];
                            $record->status = GuideExperienceStatusEnum::TO_BE_COMPLETED->value;
                            $record->save();
                            $user = User::find($record->user_id);
                            if ($user) {
                                App::setLocale($user->device_language ?? 'fr');
                                $user->notify(new MakeExperienceNonComplete(
                                    $data['raison'],
                                    $record->getTitleForLocale($user->device_language ?? 'fr'),
                                    $user->fcm_token
                                ));
                            }
                            Notification::make()->title('Notification envoyée au guide')->warning()->send();
                        }),

                    RenewSlotsAction::configure(Action::make('renouveler_creneaux')),
                ])->label('Actions')->icon('heroicon-m-ellipsis-vertical'),
            ])
            ->headerActions([
                Action::make('export_by_status')
                    ->label(function (\Livewire\Component $livewire) {
                        $labels = [
                            'en_ligne'       => 'En ligne',
                            'verification'   => 'En vérification',
                            'a_completer'    => 'À compléter',
                            'autre_document' => 'Doc. supplémentaire',
                            'hors_ligne'     => 'Hors ligne',
                            'refusee'        => 'Refusées',
                            'archivee'       => 'Archivées',
                            'supprimee'      => 'Supprimées',
                        ];
                        $tab = $livewire->activeTab ?? 'verification';
                        return 'Exporter statut : ' . ($labels[$tab] ?? $tab);
                    })
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->action(function (\Livewire\Component $livewire) {
                        $map = [
                            'en_ligne'       => \App\Enums\GuideExperienceStatusEnum::ONLINE->value,
                            'verification'   => \App\Enums\GuideExperienceStatusEnum::VERFICATION->value,
                            'a_completer'    => \App\Enums\GuideExperienceStatusEnum::TO_BE_COMPLETED->value,
                            'autre_document' => \App\Enums\GuideExperienceStatusEnum::DOCUMENT->value,
                            'hors_ligne'     => \App\Enums\GuideExperienceStatusEnum::OFFLINE->value,
                            'refusee'        => \App\Enums\GuideExperienceStatusEnum::REFUSED->value,
                            'archivee'       => \App\Enums\GuideExperienceStatusEnum::ARCHIVED->value,
                            'supprimee'      => \App\Enums\GuideExperienceStatusEnum::DELETED->value,
                        ];
                        $status = $map[$livewire->activeTab ?? 'verification']
                            ?? \App\Enums\GuideExperienceStatusEnum::VERFICATION->value;
                        return \Maatwebsite\Excel\Facades\Excel::download(
                            new \App\Exports\ExperiencesExport($status),
                            'experiences-' . $status . '.xlsx'
                        );
                    }),
            ])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGuideExperiences::route('/'),
            'view'  => Pages\ViewGuideExperience::route('/{record}'),
            'edit'  => Pages\EditGuideExperience::route('/{record}/edit'),
        ];
    }
}
