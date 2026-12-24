<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Padmission\DataLens\Data\FallbackDefinition;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Support\FallbackExpressionCompiler;
use Padmission\DataLens\Support\RelationColumnExpressionCompiler;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Relaticle\CustomFields\Models\Concerns\UsesCustomFields;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;
use Relaticle\CustomFields\Models\CustomField;
use Relaticle\CustomFields\Models\CustomFieldSection;
use Relaticle\CustomFields\Models\CustomFieldValue;

class RelationStateUser extends User
{
    protected $table = 'users';

    public function newestContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->latest('id');
    }

    public function namedContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->where('name', 'First');
    }

    public function eitherContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')
            ->where(fn (Builder $query): Builder => $query->where('name', 'First')->orWhereNull('name'));
    }

    public function rawContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->whereRaw("contacts.name = 'First'")->orderByRaw('id desc');
    }

    public function joinedLatestContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->latestOfMany()
            ->join('users as owners', 'owners.id', '=', 'contacts.user_id')
            ->where('owners.name', 'like', 'User%');
    }

    public function secondLatestContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->latestOfMany()->skip(1);
    }

    public function secondContact(): HasOne
    {
        return $this->hasOne(RelationStateContact::class, 'user_id')->orderBy('id')->skip(1);
    }

    public function latestSelectingContact(): HasOne
    {
        return $this->hasOne(RelationStateSelectingContact::class, 'user_id')->latestOfMany();
    }

    public function lastByNameContact(): HasOne
    {
        return $this->hasOne(RelationStateSortedContact::class, 'user_id')->orderBy('phone');
    }
}

class RelationStateContact extends Contact
{
    public function owner(): BelongsTo
    {
        return $this->belongsTo(RelationStateUser::class, 'user_id');
    }

    public function above(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function anyPost(): BelongsTo
    {
        return $this->belongsTo(RelationStatePost::class, 'parent_id')->withTrashed();
    }

    public function livePost(): BelongsTo
    {
        return $this->belongsTo(RelationStatePost::class, 'parent_id');
    }

    public function payable(): BelongsTo
    {
        return $this->belongsTo(RelationStatePayable::class, 'parent_id');
    }
}

class RelationStateSelectingContact extends RelationStateContact
{
    protected static function booted(): void
    {
        static::addGlobalScope('selecting', fn (Builder $query): Builder => $query->addSelect(['extra' => User::query()->selectRaw('count(*)')]));
    }
}

class RelationStateSortedContact extends RelationStateContact
{
    protected static function booted(): void
    {
        static::addGlobalScope('sorted', fn (Builder $query): Builder => $query->orderByDesc('contacts.name'));
    }
}

class RelationStatePost extends Post implements HasCustomFields
{
    use UsesCustomFields;

    protected $table = 'posts';
}

class RelationStatePayable extends Payable
{
    public function payeeable(): MorphTo
    {
        return $this->morphTo('payeeable', ownerKey: 'name');
    }

    public function trashedPost(): MorphTo
    {
        return $this->morphTo('trashedPost', 'payeeable_type', 'payeeable_id')->withTrashed();
    }

    public static function dataLensMorphTargets(): array
    {
        return [
            'payeeable' => [PayableTargetA::class, RelationStateRawTarget::class],
            'trashedPost' => [RelationStatePost::class],
        ];
    }
}

class RelationStateRawTarget extends PayableTargetA
{
    public function getTable(): string
    {
        return (new PayableTargetA)->getTable();
    }

    protected static function booted(): void
    {
        static::addGlobalScope('raw', fn (Builder $query): Builder => $query->whereRaw("{$query->getModel()->getTable()}.name <> ''"));
    }
}

class RelationStateCountry extends Country
{
    protected $table = 'countries';

    public function joinedContact(): HasOneThrough
    {
        return $this->hasOneThrough(RelationStateContact::class, RelationStateUser::class, 'country_id', 'user_id')
            ->join('posts', 'posts.user_id', '=', 'users.id')
            ->where('posts.title', 'P');
    }
}

/**
 * User A's newest contact has no parent and an older one does, so dropping the
 * newest before the limit answers with the older one's parent.
 */
function seedRelationState(): void
{
    foreach (['A', 'B'] as $name) {
        $country = Country::create(['name' => "Country {$name}", 'code' => $name]);
        $user = RelationStateUser::create(['name' => "User {$name}", 'email' => "{$name}@example.test", 'password' => 'x', 'country_id' => $country->id]);
        $root = RelationStateContact::create(['name' => "Root {$name}"]);
        RelationStateContact::create(['name' => 'First', 'phone' => '1', 'user_id' => $user->id, 'parent_id' => $root->id]);
        RelationStateContact::create(['name' => 'Second', 'phone' => '1', 'user_id' => $user->id, 'parent_id' => $name === 'A' ? null : $root->id]);
        RelationStateContact::create(['name' => 'Reader', 'phone' => '0', 'user_id' => null, 'parent_id' => null]);
    }
}

function expectSameRowsAsEloquent(string $model, string $path, string $field, ?string $accessPath = null): void
{
    $compiled = RelationColumnExpressionCompiler::compile(new $model, $path, $field);

    expect($compiled)->not->toBeNull();

    $rows = $model::query()->select('*')->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)->get();
    $expected = $rows->mapWithKeys(fn ($row): array => [$row->id => data_get($row, ($accessPath ?? $path) . ".{$field}")])->all();

    expect($rows->pluck('resolved', 'id')->all())->toBe($expected)
        ->and(array_filter($expected))->not->toBeEmpty();
}

it('reads the row Eloquent resolves through a relation with its own conditions or order', function (string $path): void {
    seedRelationState();

    expectSameRowsAsEloquent(RelationStateContact::class, $path, 'name');
})->with([
    'unqualified order, then on' => 'owner.newestContact.owner',
    'ordered relation whose next hop is missing' => 'owner.newestContact.above',
    'unqualified condition, then on' => 'owner.namedContact.above',
    'unqualified condition last' => 'owner.namedContact',
    'unqualified nested condition, then on' => 'owner.eitherContact.above',
    'raw condition and order, then on' => 'owner.rawContact.above',
    'raw condition and order last' => 'owner.rawContact',
    'global scope that selects' => 'owner.latestSelectingContact',
    'global scope that selects, then on' => 'owner.latestSelectingContact.owner',
    'global scope that orders too' => 'owner.lastByNameContact',
    'global scope that orders too, then on' => 'owner.lastByNameContact.above',
]);

it('reads the row Eloquent resolves when the ordered relation comes first', function (string $path): void {
    seedRelationState();

    expectSameRowsAsEloquent(RelationStateUser::class, $path, 'name');
})->with(['newestContact.above', 'lastByNameContact', 'latestSelectingContact']);

it('refuses a relation whose extra state would be lost', function (string $model, string $path): void {
    expect(RelationColumnExpressionCompiler::compile(new $model, $path, 'name'))->toBeNull()
        ->and(RelationColumnExpressionCompiler::compileKey(new $model, $path))->toBeNull();
})->with([
    'join on a one-of-many' => [RelationStateContact::class, 'owner.joinedLatestContact'],
    'join on a one-of-many, alone' => [RelationStateUser::class, 'joinedLatestContact'],
    'join on a through relation' => [RelationStateCountry::class, 'joinedContact'],
    'offset on a one-of-many' => [RelationStateContact::class, 'owner.secondLatestContact'],
    'offset on an ordered relation' => [RelationStateUser::class, 'secondContact'],
    'raw SQL on a morph target' => [RelationStateContact::class, 'payable.payeeable@' . RelationStateRawTarget::class],
    'offset in the middle' => [RelationStateContact::class, 'owner.secondContact.above'],
]);

it('follows a custom owner key on a morph relation', function (string $model, string $path, string $accessPath): void {
    PayableTargetA::create(['name' => 'decoy', 'email' => 'decoy@example.test']);
    PayableTargetA::create(['name' => '900', 'email' => 'right@example.test']);
    $payable = RelationStatePayable::create(['amount' => 1, 'payeeable_type' => PayableTargetA::class, 'payeeable_id' => 900]);
    RelationStateContact::create(['name' => 'C', 'parent_id' => $payable->id]);

    expectSameRowsAsEloquent($model, $path, 'email', $accessPath);
})->with([
    'first' => [RelationStatePayable::class, 'payeeable@' . PayableTargetA::class, 'payeeable'],
    'later' => [RelationStateContact::class, 'payable.payeeable@' . PayableTargetA::class, 'payable.payeeable'],
]);

it('reads a custom field of a deleted record only through a relation that includes deleted records', function (string $model, string $path, ?string $expected): void {
    config()->set('data-lens.integrations.custom_fields', true);

    $section = CustomFieldSection::create(['entity_type' => RelationStatePost::class, 'code' => 'main', 'name' => 'Main', 'type' => 'section', 'active' => true]);
    $field = CustomField::create(['entity_type' => RelationStatePost::class, 'custom_field_section_id' => $section->getKey(), 'code' => 'note', 'name' => 'Note', 'type' => 'text', 'active' => true]);
    $post = RelationStatePost::create(['title' => 'P', 'content' => 'c']);
    CustomFieldValue::create(['custom_field_id' => $field->getKey(), 'entity_type' => RelationStatePost::class, 'entity_id' => $post->id, $field->getValueColumn() => 'kept']);
    $post->delete();

    RelationStateContact::create(['name' => 'C', 'parent_id' => $post->id]);
    RelationStatePayable::create(['amount' => 1, 'payeeable_type' => RelationStatePost::class, 'payeeable_id' => $post->id]);

    $compiled = FallbackExpressionCompiler::compile(
        FallbackDefinition::from(['sources' => [['relationship' => $path, 'field' => 'custom_fields::note']]]),
        new $model,
        ColumnType::TEXT,
    );

    expect($model::query()->selectRaw("{$compiled->sql} as resolved", $compiled->bindings)->value('resolved'))->toBe($expected);
})->with([
    'with deleted records' => [RelationStateContact::class, 'anyPost', 'kept'],
    'without them' => [RelationStateContact::class, 'livePost', null],
    'morph with deleted records' => [RelationStatePayable::class, 'trashedPost@' . RelationStatePost::class, 'kept'],
]);
