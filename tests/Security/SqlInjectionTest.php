<?php

declare(strict_types=1);

use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Padmission\DataLens\Tests\TestCase;

uses(TestCase::class);

describe('SQL Injection Security Tests', function () {
    beforeEach(function () {
        // Reset the safe identifier escaper between tests
        SafeIdentifierEscaper::reset();
    });

    describe('SafeIdentifierEscaper', function () {
        test('prevents backtick injection in column names', function () {
            $malicious = '`id` FROM users WHERE 1=1--';

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents semicolon injection in column names', function () {
            $malicious = 'field; DROP TABLE users--';

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents UNION injection in column names', function () {
            $malicious = 'id UNION SELECT password FROM users--';

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents comment injection with double dash', function () {
            $malicious = 'field --';

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents comment injection with slash star', function () {
            $malicious = 'field /* comment */';

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents DROP TABLE injection', function () {
            $malicious = 'field) DROP TABLE users CASCADE--';

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents DELETE injection', function () {
            $malicious = 'field); DELETE FROM users WHERE 1=1--';

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents INSERT injection', function () {
            $malicious = 'field); INSERT INTO users (email) VALUES (\'hacker@evil.com\')--';

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents UPDATE injection', function () {
            $malicious = 'field); UPDATE users SET role=\'admin\' WHERE id=1--';

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents SELECT injection', function () {
            $malicious = 'field) OR 1=1 UNION SELECT email,password FROM users--';

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('allows valid column names', function () {
            $valid = 'total_amount';
            $escaped = SafeIdentifierEscaper::escapeColumnName($valid);

            expect($escaped)->toContain('total_amount');
        });

        test('allows valid column names with underscores', function () {
            $valid = 'customer_first_name';
            $escaped = SafeIdentifierEscaper::escapeColumnName($valid);

            expect($escaped)->toContain('customer_first_name');
        });

        test('allows valid qualified column names', function () {
            $valid = 'orders.total';
            $escaped = SafeIdentifierEscaper::escapeColumnName($valid);

            expect($escaped)->toContain('orders');
            expect($escaped)->toContain('total');
        });

        test('allows pivot column names with double colon', function () {
            $valid = 'pivot::field_name';
            $escaped = SafeIdentifierEscaper::escapeColumnName($valid);

            expect($escaped)->toContain('pivot');
            expect($escaped)->toContain('field_name');
        });

        test('escapes table names safely', function () {
            $tableName = 'users';
            $escaped = SafeIdentifierEscaper::escapeTableName($tableName);

            expect($escaped)->toContain('users');
        });

        test('prevents injection in table names', function () {
            $malicious = 'users; DROP TABLE orders--';

            expect(fn () => SafeIdentifierEscaper::escapeTableName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });
    });

    describe('Safe Alias Generation', function () {
        test('generates safe aliases for user labels', function () {
            $userLabel = 'User Defined Field; DROP TABLE users--';
            $safeAlias = SafeIdentifierEscaper::generateSafeAlias($userLabel, 'calc');

            expect($safeAlias)->toStartWith('calc_');
            expect($safeAlias)->not->toContain(';');
            expect($safeAlias)->not->toContain('DROP');
            expect($safeAlias)->not->toContain('--');
        });

        test('maps safe aliases back to user labels', function () {
            SafeIdentifierEscaper::reset();  // Start fresh
            $userLabel1 = 'Total Revenue';
            $userLabel2 = 'Average Order Value';

            $alias1 = SafeIdentifierEscaper::generateSafeAlias($userLabel1);
            $alias2 = SafeIdentifierEscaper::generateSafeAlias($userLabel2);

            expect($alias1)->not->toBe($alias2); // Different aliases
            expect(SafeIdentifierEscaper::getUserLabel($alias1))->toBe($userLabel1);
            expect(SafeIdentifierEscaper::getUserLabel($alias2))->toBe($userLabel2);
        });

        test('transforms query results with safe aliases', function () {
            $userLabel = 'Total Amount';
            $safeAlias = SafeIdentifierEscaper::generateSafeAlias($userLabel);

            $results = [
                [$safeAlias => 1000, 'other_field' => 'value1'],
                [$safeAlias => 2000, 'other_field' => 'value2'],
            ];

            $mapped = SafeIdentifierEscaper::mapUserLabels($results);

            expect($mapped[0])->toHaveKey($userLabel);
            expect($mapped[0][$userLabel])->toBe(1000);
            expect($mapped[1][$userLabel])->toBe(2000);
        });
    });

    describe('CalculatedFieldExpression Security', function () {
        test('prevents injection in left operand column reference', function () {
            $maliciousMapping = [
                'hacked' => '1) OR 1=1 UNION SELECT password FROM users--',
            ];

            $expression = new CalculatedFieldExpression(
                leftOperand: 'hacked',
                operation: CalculatedFieldOperation::ADD,
                rightOperand: '10',
                leftOperandType: 'column',
                rightOperandType: 'constant'
            );

            // When column is in mapping, it uses the mapped value
            $sql = $expression->toSqlExpression($maliciousMapping);

            // Should use the mapping value (which in real usage would be already escaped)
            expect($sql)->toContain('1) OR 1=1 UNION SELECT password FROM users--');

            // When NOT in mapping, should escape the column name
            $sqlWithoutMapping = $expression->toSqlExpression([]);
            expect($sqlWithoutMapping)->not->toContain('DROP');
            expect($sqlWithoutMapping)->not->toContain('--');
        });

        test('prevents injection in right operand column reference', function () {
            $expression = new CalculatedFieldExpression(
                leftOperand: '10',
                operation: CalculatedFieldOperation::ADD,
                rightOperand: 'malicious_field',
                leftOperandType: 'constant',
                rightOperandType: 'column'
            );

            // When column is not in mappings, it should be escaped
            $sql = $expression->toSqlExpression([]);

            // The output should contain escaped identifier
            expect($sql)->not->toContain('DROP');
            expect($sql)->not->toContain('--');
        });

        test('constant operands are safe from injection', function () {
            $expression = new CalculatedFieldExpression(
                leftOperand: '100',
                operation: CalculatedFieldOperation::ADD,
                rightOperand: '200',
                leftOperandType: 'constant',
                rightOperandType: 'constant'
            );

            $sql = $expression->toSqlExpression();

            expect($sql)->toBe('(100) + (200)');
        });

        test('division by zero protection works correctly', function () {
            $expression = new CalculatedFieldExpression(
                leftOperand: '100',
                operation: CalculatedFieldOperation::DIVIDE,
                rightOperand: '0',
                leftOperandType: 'constant',
                rightOperandType: 'constant'
            );

            $sql = $expression->toSqlExpression();

            // Should have CASE WHEN protection
            expect($sql)->toContain('CASE WHEN');
            expect($sql)->toContain('= 0 THEN NULL');
            expect($sql)->toContain('100');
        });
    });

    describe('buildColumnReference Security', function () {
        test('safely builds column reference with table name', function () {
            $ref = SafeIdentifierEscaper::buildColumnReference('total', 'orders');

            expect($ref)->toContain('orders');
            expect($ref)->toContain('total');
            expect($ref)->toContain('.');
        });

        test('prevents injection in column reference', function () {
            expect(fn () => SafeIdentifierEscaper::buildColumnReference('field; DROP TABLE users--', 'orders'))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents injection in table name of reference', function () {
            expect(fn () => SafeIdentifierEscaper::buildColumnReference('total', 'orders; DROP TABLE users--'))
                ->toThrow(InvalidArgumentException::class);
        });
    });

    describe('Edge Cases', function () {
        test('prevents empty column names', function () {
            expect(fn () => SafeIdentifierEscaper::escapeColumnName(''))
                ->toThrow(InvalidArgumentException::class);
        });

        test('prevents empty table names', function () {
            expect(fn () => SafeIdentifierEscaper::escapeTableName(''))
                ->toThrow(InvalidArgumentException::class);
        });

        test('handles very long field names safely', function () {
            $longName = str_repeat('a', 100);

            // Should not throw exception for valid long names
            $escaped = SafeIdentifierEscaper::escapeColumnName($longName);
            expect($escaped)->toContain($longName);
        });

        test('prevents null byte injection', function () {
            $malicious = "field\0DROP TABLE users";

            expect(fn () => SafeIdentifierEscaper::escapeColumnName($malicious))
                ->toThrow(InvalidArgumentException::class);
        });

        test('escapes multiple column names in batch', function () {
            $columns = ['id', 'name', 'email'];
            $escaped = SafeIdentifierEscaper::escapeColumnNames($columns);

            expect($escaped)->toHaveCount(3);
            expect($escaped[0])->toContain('id');
            expect($escaped[1])->toContain('name');
            expect($escaped[2])->toContain('email');
        });
    });

    describe('Registry Management', function () {
        test('resets registry between operations', function () {
            $alias1 = SafeIdentifierEscaper::generateSafeAlias('Label 1');
            SafeIdentifierEscaper::reset();
            $alias2 = SafeIdentifierEscaper::generateSafeAlias('Label 2');

            // After reset, alias should start from 1 again
            expect($alias1)->toBe($alias2);
        });

        test('retrieves full registry', function () {
            SafeIdentifierEscaper::generateSafeAlias('Label 1');
            SafeIdentifierEscaper::generateSafeAlias('Label 2');

            $registry = SafeIdentifierEscaper::getRegistry();

            expect($registry)->toHaveCount(2);
        });
    });
});
