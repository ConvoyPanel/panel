<?php

namespace App\Console\Commands\Maintenance;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use PhpToken;
use RuntimeException;
use Symfony\Component\Finder\Finder;

/**
 * Collects every English message passed to `__()` or `trans_choice()` into `lang/en.json`, the
 * file translators work from. The counterpart of `npm run i18n:extract`, run by whoever changes a
 * message; CI fails when the committed file is out of date.
 */
class ExtractTranslationsCommand extends Command
{
    protected $signature = 'lang:extract';

    protected $description = 'Collect the messages in PHP and the email templates into lang/en.json.';

    private const FUNCTIONS = ['__', 'trans', 'trans_choice'];

    /** What the framework passes through the translator itself and the API answers with. */
    private const FRAMEWORK_MESSAGES = [
        '(and :count more error)',
        '(and :count more errors)',
    ];

    public function handle(): int
    {
        $messages = self::FRAMEWORK_MESSAGES;

        // The answers to an error are in bootstrap/app.php.
        $files = Finder::create()->files()->in([app_path(), base_path('bootstrap')])->exclude('cache')->name('*.php');

        foreach ($files as $file) {
            array_push($messages, ...$this->messagesIn($file->getContents(), $file->getRelativePathname()));
        }

        foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
            preg_match_all('/\{\{(.*?)\}\}/s', $file->getContents(), $echoes);
            array_push($messages, ...$this->messagesIn(
                '<?php '.implode(';', $echoes[1]),
                $file->getRelativePathname(),
            ));
        }

        $messages = array_unique($messages);
        sort($messages, SORT_STRING);

        File::put(
            lang_path('en.json'),
            json_encode(
                array_combine($messages, $messages),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            )."\n",
        );

        $this->info(count($messages).' messages in lang/en.json');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function messagesIn(string $code, string $path): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));
        $messages = [];

        foreach ($tokens as $i => $token) {
            if (! $token->is(T_STRING)
                || ! in_array($token->text, self::FUNCTIONS, true)
                || ! ($tokens[$i + 1] ?? null)?->is('(')
                || ($tokens[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION])) {
                continue;
            }

            $argument = $tokens[$i + 2];

            if (! $argument->is(T_CONSTANT_ENCAPSED_STRING) || ! $tokens[$i + 3]->is([',', ')'])) {
                throw new RuntimeException(
                    "{$path}:{$token->line}: {$token->text}() needs the whole message as one plain string.",
                );
            }

            $message = $this->unquote($argument->text);

            // `validation.ipv4` and the like live in lang/en/*.php.
            if (preg_match('/^[a-z_]+(\.[a-z0-9_]+)+$/', $message) !== 1) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    private function unquote(string $literal): string
    {
        $body = substr($literal, 1, -1);

        return $literal[0] === "'"
            ? strtr($body, ["\\'" => "'", '\\\\' => '\\'])
            : stripcslashes($body);
    }
}
