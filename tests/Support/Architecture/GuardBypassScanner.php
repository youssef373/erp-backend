<?php

namespace Tests\Support\Architecture;

use App\Concerns\HasDocumentNumber;
use App\Concerns\HasLifecycle;
use App\Concerns\LocksWithParentDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use ReflectionClass;

/**
 * Finds application code that writes to guarded models without firing model events.
 *
 * Guarded models are documents (HasLifecycle), numbered documents
 * (HasDocumentNumber) and document lines (LocksWithParentDocument). Their guards,
 * numbering and the audit trail run on model events, so query-builder writes,
 * raw SQL on their tables and withoutEvents()
 * slip past them silently.
 *
 * The scan is text-based and best effort: comments are ignored and each
 * statement is checked on its own. It catches the common accidental patterns,
 * not deliberate obfuscation. Writes through a relation, such as
 * `$order->lines()->update([...])`, cannot be told apart from safe calls and are not detected.
 */
final class GuardBypassScanner
{
    /**
     * Calls that return a model instance, so a later update or delete fires its events.
     */
    private const INSTANCE_FINDERS = '/->\s*(find|findOrFail|first|firstOrFail|sole)\s*\(|::\s*(find|findOrFail|first|firstOrFail|sole)\s*\(/';

    /**
     * @param  array<string, string>  $guardedModels  Short class name => table name.
     */
    public function __construct(private array $guardedModels) {}

    /**
     * Builds a scanner for the guarded models defined under the given directory.
     */
    public static function discover(string $appPath): self
    {
        $guarded = [];

        foreach (File::allFiles($appPath) as $file) {
            $class = self::classDeclaredIn($file->getContents());

            if ($class === null || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            if ((new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $traits = class_uses_recursive($class);

            if (array_intersect([HasDocumentNumber::class, HasLifecycle::class, LocksWithParentDocument::class], $traits) !== []) {
                $guarded[class_basename($class)] = (new $class)->getTable();
            }
        }

        return new self($guarded);
    }

    /**
     * Scans every PHP file under the directory.
     *
     * @return list<string> Violations as "<path relative to the project>: <rule>".
     */
    public function scanDirectory(string $path): array
    {
        $violations = [];

        foreach (File::allFiles($path) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = ltrim(str_replace(base_path(), '', $file->getPathname()), '/\\');
            array_push($violations, ...$this->scanSource($relative, $file->getContents()));
        }

        return $violations;
    }

    /**
     * Scans one PHP source.
     *
     * @return list<string> Violations as "<path>: <rule>".
     */
    public function scanSource(string $path, string $source): array
    {
        $violations = [];

        foreach ($this->statements($source) as $statement) {
            foreach ($this->violationsIn($statement) as $rule) {
                $violations[] = "{$path}: {$rule} in `".trim(preg_replace('/\s+/', ' ', $statement)).'`';
            }
        }

        return $violations;
    }

    /**
     * The rules one statement breaks.
     *
     * @return list<string>
     */
    private function violationsIn(string $statement): array
    {
        $rules = [];

        if (preg_match('/->\s*withoutEvents\s*\(|::\s*withoutEvents\s*\(/', $statement)) {
            $rules[] = 'withoutEvents() skips the lifecycle guard';
        }

        if (preg_match('/DB::table\(\s*[\'"](\w+)[\'"]/', $statement, $match)
            && in_array($match[1], $this->guardedModels, true)
            && preg_match('/->\s*(update|insert\w*|delete|upsert)\s*\(/', $statement)) {
            $rules[] = "raw write to guarded table {$match[1]}";
        }

        if (preg_match('/DB::(update|insert|delete|statement|unprepared)\s*\(/', $statement)) {
            foreach ($this->guardedModels as $table) {
                if (preg_match('/\b'.preg_quote($table, '/').'\b/', $statement)) {
                    $rules[] = "raw SQL naming guarded table {$table}";
                }
            }
        }

        foreach (array_keys($this->guardedModels) as $model) {
            $call = '(?<![\w])(?:[\w\\\\]*\\\\)?'.preg_quote($model, '/').'::';

            if (! preg_match("/{$call}/", $statement)) {
                continue;
            }

            if (preg_match("/{$call}\s*(insert\w*|upsert)\s*\(/", $statement)) {
                $rules[] = "query insert on guarded model {$model}";
            } elseif (preg_match('/->\s*(update|delete|forceDelete|increment|decrement)\s*\(/', $statement)
                && ! preg_match(self::INSTANCE_FINDERS, $statement)) {
                $rules[] = "query-builder write on guarded model {$model}";
            }
        }

        return $rules;
    }

    /**
     * Splits the source into statements, with comments removed.
     *
     * Splitting on ';' tokens keeps semicolons inside strings intact.
     *
     * @return list<string>
     */
    private function statements(string $source): array
    {
        $statements = [];
        $current = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                continue;
            }

            if ($token === ';') {
                $statements[] = $current;
                $current = '';

                continue;
            }

            $current .= is_array($token) ? $token[1] : $token;
        }

        if (trim($current) !== '') {
            $statements[] = $current;
        }

        return $statements;
    }

    /**
     * The fully qualified name of the class declared in a source, if any.
     *
     * @return class-string|null
     */
    private static function classDeclaredIn(string $source): ?string
    {
        if (! preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*class\s+(\w+)/m', $source, $class)) {
            return null;
        }

        $namespace = preg_match('/^namespace\s+([\w\\\\]+)\s*;/m', $source, $match) ? $match[1].'\\' : '';

        return $namespace.$class[1];
    }
}
