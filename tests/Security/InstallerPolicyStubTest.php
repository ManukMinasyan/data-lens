<?php

declare(strict_types=1);

use Illuminate\Console\OutputStyle;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Gate;
use Padmission\DataLens\Commands\DataLensCommand;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

uses(TestCase::class);

function installerPolicyStub(): string
{
    $command = new DataLensCommand(new Filesystem);
    $method = new ReflectionMethod($command, 'getPolicyContent');

    return $method->invoke($command);
}

function installerPolicyMethodBody(string $content, string $method): string
{
    preg_match('/function ' . preg_quote($method, '/') . '\([^)]*\): bool\s*\{(.*?)\n    \}/s', $content, $matches);

    return $matches[1] ?? '';
}

it('does not generate an allow-all CustomReport policy stub', function (): void {
    $content = installerPolicyStub();

    expect($content)
        ->toContain('isAccessibleBy')
        ->toContain('function manageApi')
        ->toContain('function manageSchedules')
        ->toContain('function export');

    expect(installerPolicyMethodBody($content, 'view'))
        ->toContain('isAccessibleBy')
        ->not->toContain('return true');

    foreach (['update', 'delete', 'share', 'schedule'] as $method) {
        expect(installerPolicyMethodBody($content, $method))
            ->toContain('isCreator')
            ->not->toContain('return true');
    }

    foreach (['manageApi' => '$this->update(', 'manageSchedules' => '$this->schedule(', 'export' => '$this->view('] as $method => $delegate) {
        expect(installerPolicyMethodBody($content, $method))
            ->toContain($delegate)
            ->not->toContain('return true');
    }
});

it('generates a policy that decides exactly like the built-in policy', function (): void {
    config()->set('data-lens.api.enabled', true);
    config()->set('data-lens.scheduling.enabled', true);
    config()->set('data-lens.exports.enabled', true);

    if (! class_exists('App\Models\User')) {
        class_alias(User::class, 'App\Models\User');
    }

    if (! class_exists('App\Policies\CustomReportPolicy', false)) {
        eval(substr(installerPolicyStub(), strlen('<?php')));
    }

    $owner = User::factory()->create();
    $sharedViewer = User::factory()->create();
    $stranger = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($sharedViewer);

    $decisions = function () use ($owner, $sharedViewer, $stranger, $report): array {
        $matrix = [];

        foreach (['owner' => $owner, 'shared viewer' => $sharedViewer, 'stranger' => $stranger] as $label => $user) {
            $this->actingAs($user);
            $fresh = $report->fresh();

            $matrix[$label] = [
                'view' => Gate::allows('view', $fresh),
                'update' => Gate::allows('update', $fresh),
                'delete' => Gate::allows('delete', $fresh),
                'share' => Gate::allows('share', $fresh),
                'schedule' => Gate::allows('schedule', $fresh),
                'export' => Utils::canExport($fresh),
                'manageApi' => Utils::canManageApi($fresh),
                'manageSchedules' => Utils::canManageSchedules($fresh),
            ];
        }

        return $matrix;
    };

    $builtIn = $decisions();

    Gate::policy(CustomReport::class, 'App\Policies\CustomReportPolicy');

    expect($decisions())->toBe($builtIn);
});

it('treats generating a host policy stub as opt-in', function (): void {
    $command = new DataLensCommand(new Filesystem);
    $confirmed = null;

    $command->setOutput(new class($confirmed) extends OutputStyle
    {
        public function __construct(public mixed &$confirmed)
        {
            parent::__construct(new ArrayInput([]), new NullOutput);
        }

        public function confirm($question, $default = true): bool
        {
            $this->confirmed = $default;

            return (bool) $default;
        }
    });

    $policyPath = app_path('Policies/CustomReportPolicy.php');
    $existedBefore = file_exists($policyPath);

    (new ReflectionMethod($command, 'offerPolicyGeneration'))->invoke($command);

    expect($confirmed)->toBeFalse();
    expect(file_exists($policyPath))->toBe($existedBefore);
});

function installerAllowAllWarning(string $policyContents): string
{
    $files = new class($policyContents) extends Filesystem
    {
        public function __construct(private string $contents) {}

        public function exists($path): bool
        {
            return true;
        }

        public function get($path, $lock = false): string
        {
            return $this->contents;
        }
    };

    $command = new DataLensCommand($files);
    $output = new BufferedOutput;
    $command->setOutput(new OutputStyle(new ArrayInput([]), $output));

    (new ReflectionMethod($command, 'warnAboutAllowAllPolicy'))->invoke($command);

    return $output->fetch();
}

it('warns when an existing CustomReportPolicy lets everyone view every report', function (): void {
    $legacyStub = <<<'PHP'
    class CustomReportPolicy
    {
        public function view(User $user, CustomReport $customReport): bool
        {
            return true;
        }
    }
    PHP;

    expect(installerAllowAllWarning($legacyStub))->toContain('lets every user view every report');
});

it('does not warn about a scoped CustomReportPolicy', function (): void {
    expect(installerAllowAllWarning(installerPolicyStub()))->toBe('');
});
