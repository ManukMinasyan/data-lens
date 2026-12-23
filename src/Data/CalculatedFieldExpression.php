<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use InvalidArgumentException;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\DateTimeUnit;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Padmission\DataLens\Support\CompiledExpression;
use Padmission\DataLens\Support\DateExpressionCompiler;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;

class CalculatedFieldExpression extends Data
{
    public function __construct(
        public string $leftOperand = '0',
        #[WithCast(EnumCast::class)]
        public ?CalculatedFieldOperation $operation = null,
        public string $rightOperand = '0',
        public ?string $leftOperandType = null,
        public ?string $rightOperandType = null,
        public ?string $leftOperandLabel = null,
        public ?string $rightOperandLabel = null,
        public ?string $dateUnit = null
    ) {
        // Set default operation if not provided
        if (! $this->operation instanceof CalculatedFieldOperation) {
            $this->operation = CalculatedFieldOperation::ADD;
        }
        // Validate operands are not empty during construction
        if (trim($this->leftOperand) === '') {
            throw new InvalidArgumentException('Left operand cannot be empty in calculated field expression');
        }

        if (trim($this->rightOperand) === '') {
            throw new InvalidArgumentException('Right operand cannot be empty in calculated field expression');
        }

        // Skip operand type validation for date operations
        if (! $this->operation->isDateOperation()) {
            if ($this->leftOperandType !== null && ! in_array($this->leftOperandType, ['column', 'constant'])) {
                throw new InvalidArgumentException('Invalid left operand type: ' . $this->leftOperandType);
            }

            if ($this->rightOperandType !== null && ! in_array($this->rightOperandType, ['column', 'constant'])) {
                throw new InvalidArgumentException('Invalid right operand type: ' . $this->rightOperandType);
            }
        }
    }

    public function isLeftOperandConstant(): bool
    {
        return $this->leftOperandType === 'constant';
    }

    public function isRightOperandConstant(): bool
    {
        return $this->rightOperandType === 'constant';
    }

    public function isLeftOperandColumn(): bool
    {
        return $this->leftOperandType === 'column';
    }

    public function isRightOperandColumn(): bool
    {
        return $this->rightOperandType === 'column';
    }

    public function getLeftOperandValue(): string | float | int
    {
        if ($this->isLeftOperandConstant()) {
            if (! is_numeric($this->leftOperand)) {
                throw new InvalidArgumentException('Constant operands in calculated fields must be numeric values');
            }

            return (float) $this->leftOperand;
        }

        return $this->leftOperand;
    }

    public function getRightOperandValue(): string | float | int
    {
        if ($this->isRightOperandConstant()) {
            if (! is_numeric($this->rightOperand)) {
                throw new InvalidArgumentException('Constant operands in calculated fields must be numeric values');
            }

            return (float) $this->rightOperand;
        }

        return $this->rightOperand;
    }

    /**
     * Sanitize constant operand values to prevent SQL injection
     */
    private function sanitizeConstantOperand(string | float | int $value): string
    {
        // Only allow numeric values for calculated field constants
        if (! is_numeric($value)) {
            throw new InvalidArgumentException('Constant operands in calculated fields must be numeric values');
        }

        // Cast to float to ensure proper numeric formatting
        return (string) (float) $value;
    }

    public function toHumanReadable(): string
    {
        $leftLabel = $this->leftOperandLabel ?? $this->leftOperand;
        $rightLabel = $this->rightOperandLabel ?? $this->rightOperand;

        if ($this->operation->isDateOperation()) {
            if ($this->dateUnit === null) {
                throw new InvalidArgumentException('Date unit is required for date operations');
            }
            $unit = $this->dateUnit ?? '';

            return match ($this->operation) {
                CalculatedFieldOperation::DATE_ADD => "{$leftLabel} + {$rightLabel} {$unit}",
                CalculatedFieldOperation::DATE_SUBTRACT => "{$leftLabel} - {$rightLabel} {$unit}",
                CalculatedFieldOperation::DATE_DIFF => "{$leftLabel} ↔ {$rightLabel} ({$unit})",
                default => "{$leftLabel} {$this->operation->getSymbol()} {$rightLabel}",
            };
        }

        return "{$leftLabel} {$this->operation->getSymbol()} {$rightLabel}";
    }

    /**
     * Compile to SQL together with its parameters.
     *
     * Operand order in the emitted SQL is not stable across drivers and
     * operations — MySQL's DATE_DIFF reverses the operands, Postgres' date-diff
     * repeats both several times, and DIVIDE/MODULO emit the right operand
     * twice. Rather than enumerate every combination, the binding order is
     * derived by locating each operand fragment inside the finished SQL, which
     * is correct for any shape the compilers produce.
     *
     * @param  array<string, string>  $columnMappings
     * @param  array<string, array<int, mixed>>  $mappingBindings  bindings keyed by the same mapping key
     */
    public function toCompiledExpression(
        array $columnMappings = [],
        array $mappingBindings = [],
        ?string $driver = null,
    ): CompiledExpression {
        $leftHasBindings = ! $this->isLeftOperandConstant() && ! empty($mappingBindings[$this->leftOperand]);
        $rightHasBindings = ! $this->isRightOperandConstant() && ! empty($mappingBindings[$this->rightOperand]);

        if (! $leftHasBindings && ! $rightHasBindings) {
            return new CompiledExpression($this->toSqlExpression($columnMappings, $driver));
        }

        // Compile once with a unique sentinel standing in for each operand, so
        // two operands that happen to emit identical SQL (two custom fields
        // differ only in their bound id) stay distinguishable. Keying by the
        // SQL text instead would collapse them and apply one operand's
        // bindings to both.
        $leftToken = '__dl_operand_left__';
        $rightToken = '__dl_operand_right__';

        $tokenMappings = $columnMappings;

        if ($leftHasBindings) {
            $tokenMappings[$this->leftOperand] = $leftToken;
        }

        if ($rightHasBindings) {
            $tokenMappings[$this->rightOperand] = $rightToken;
        }

        $tokenSql = $this->toSqlExpression($tokenMappings, $driver);

        $occurrences = [];

        foreach ([[$leftToken, $this->leftOperand, $leftHasBindings], [$rightToken, $this->rightOperand, $rightHasBindings]] as [$token, $operand, $hasBindings]) {
            if (! $hasBindings) {
                continue;
            }

            $offset = 0;

            while (($position = strpos($tokenSql, $token, $offset)) !== false) {
                $occurrences[] = [$position, $mappingBindings[$operand]];
                $offset = $position + strlen($token);
            }
        }

        usort($occurrences, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $sql = strtr($tokenSql, [
            $leftToken => $columnMappings[$this->leftOperand] ?? $leftToken,
            $rightToken => $columnMappings[$this->rightOperand] ?? $rightToken,
        ]);

        return new CompiledExpression(
            $sql,
            $occurrences === [] ? [] : array_merge(...array_column($occurrences, 1)),
        );
    }

    public function toSqlExpression(array $columnMappings = [], ?string $driver = null): string
    {
        // Validate operands are not empty strings (but allow "0")
        if ($this->leftOperand === '') {
            throw new InvalidArgumentException('Left operand cannot be empty for calculated field expression');
        }

        if ($this->rightOperand === '') {
            throw new InvalidArgumentException('Right operand cannot be empty for calculated field expression');
        }

        $leftSql = $this->isLeftOperandConstant()
            ? $this->sanitizeConstantOperand($this->getLeftOperandValue())
            : ($columnMappings[$this->leftOperand] ?? SafeIdentifierEscaper::escapeColumnName($this->leftOperand));

        $rightSql = $this->isRightOperandConstant()
            ? $this->sanitizeConstantOperand($this->getRightOperandValue())
            : ($columnMappings[$this->rightOperand] ?? SafeIdentifierEscaper::escapeColumnName($this->rightOperand));

        // Additional validation to ensure SQL parts are not empty strings
        if ($leftSql === '') {
            throw new InvalidArgumentException('Left SQL operand cannot be empty after mapping');
        }

        if ($rightSql === '') {
            throw new InvalidArgumentException('Right SQL operand cannot be empty after mapping');
        }

        if ($this->operation->isDateOperation()) {
            if ($this->dateUnit === null) {
                throw new InvalidArgumentException('Date unit is required for date operations');
            }

            return DateExpressionCompiler::compile(
                $this->operation,
                DateTimeUnit::from($this->dateUnit),
                $leftSql,
                $rightSql,
                $driver,
            );
        }

        if ($this->operation === CalculatedFieldOperation::DIVIDE) {
            return "CASE WHEN ({$rightSql}) = 0 THEN NULL ELSE ({$leftSql}) / ({$rightSql}) END";
        }

        if ($this->operation === CalculatedFieldOperation::MODULO) {
            return "CASE WHEN ({$rightSql}) = 0 THEN NULL ELSE ({$leftSql}) % ({$rightSql}) END";
        }

        return "({$leftSql}) {$this->operation->getSymbol()} ({$rightSql})";
    }

    /**
     * Override the from method to handle empty or incomplete data
     */
    public static function from(mixed ...$payloads): static
    {
        // Handle empty array case
        if (count($payloads) === 1 && is_array($payloads[0]) && empty($payloads[0])) {
            // Return a default/empty expression
            return new static(
                leftOperand: '0',
                operation: CalculatedFieldOperation::ADD,
                rightOperand: '0',
                leftOperandType: 'constant',
                rightOperandType: 'constant'
            );
        }

        // Handle array with missing required fields
        if (count($payloads) === 1 && is_array($payloads[0])) {
            $data = $payloads[0];

            // Ensure required fields have defaults
            if (! isset($data['leftOperand']) || $data['leftOperand'] === '') {
                $data['leftOperand'] = '0';
            }
            if (! isset($data['rightOperand']) || $data['rightOperand'] === '') {
                $data['rightOperand'] = '0';
            }
            $data['operation'] ??= CalculatedFieldOperation::ADD->value;

            $payloads[0] = $data;
        }

        return parent::from(...$payloads);
    }
}
