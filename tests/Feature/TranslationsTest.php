<?php

use App\Models\User;
use App\Notifications\PasswordResetRequested;
use App\Services\Api\CreateAccountTokenService;
use App\Support\Locales;
use App\Support\PseudoTranslator;
use Illuminate\Support\Facades\Route;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

it('has every message in lang/en.json', function () {
    $committed = file_get_contents(lang_path('en.json'));

    try {
        $this->artisan('lang:extract')->assertSuccessful();
        $extracted = file_get_contents(lang_path('en.json'));
    } finally {
        file_put_contents(lang_path('en.json'), $committed);
    }

    expect($extracted)->toBe($committed, 'Run `php artisan lang:extract` and commit lang/en.json.');
});

/**
 * Finds English handed straight to something that shows it: an HTTP exception, a validation
 * failure or a policy's refusal. What the person reads from there never went through `__()`.
 */
it('translates every message a response shows', function () {
    // Read by Anchor, by the provisioner scripts, or matched on their English.
    $english = '~^(Console|Http/Controllers/(Anchor|Provisioning)|Http/Middleware/AnchorAuthenticate|Services/Anchor/Anchor(SelfRegistration|Identity|Enrollment)|Exceptions/(Proxmox/AgentUnavailable|Http/Api|Service/(Api|Image/ImageDownloadFailed|Server/GuestCreationFailed)|Model))~';
    $parser = (new ParserFactory)->createForHostVersion();
    $finder = new NodeFinder;
    $missed = [];

    $isSink = fn (Node $node): bool => match (true) {
        $node instanceof Expr\New_ => $node->class instanceof Node\Name
            && str_ends_with($node->class->getLast(), 'HttpException'),
        $node instanceof Expr\StaticCall => $node->class instanceof Node\Name
            && $node->name instanceof Node\Identifier
            && ($node->class->getLast() === 'RefusedException'
                || in_array($node->class->getLast().'::'.$node->name, ['ValidationException::withMessages', 'Response::deny'], true)),
        $node instanceof Expr\FuncCall => ($node->name instanceof Expr\Variable && $node->name->name === 'fail')
            || ($node->name instanceof Node\Name && in_array($node->name->getLast(), ['abort', 'abort_if', 'abort_unless'], true)),
        $node instanceof Expr\MethodCall => $node->name instanceof Node\Identifier
            && ($node->name->name === 'deny'
                || ($node->name->name === 'add' && $node->var instanceof Expr\MethodCall && $node->var->name instanceof Node\Identifier && $node->var->name->name === 'errors')),
        default => false,
    };

    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        $path = $file->getRelativePathname();

        if (preg_match($english, $path) === 1) {
            continue;
        }

        $tree = $parser->parse($file->getContents());

        // An HTTP exception class words itself in its constructor.
        $isHttpException = str_starts_with($path, 'Exceptions/');

        foreach ($finder->find($tree, fn (Node $node): bool => $isSink($node)
            || ($isHttpException && $node instanceof Expr\StaticCall && (string) ($node->name->name ?? '') === '__construct')) as $sink) {
            $translated = $finder->find($sink->args, fn (Node $node): bool => $node instanceof Expr\FuncCall
                && $node->name instanceof Node\Name
                && in_array($node->name->getLast(), ['__', 'trans', 'trans_choice'], true));
            $within = array_merge(...array_map(
                fn (Node $call): array => array_map(spl_object_id(...), $finder->find([$call], fn (Node $node): bool => $node instanceof Node\Scalar\String_ || $node instanceof Node\InterpolatedStringPart)),
                $translated,
            ) ?: [[]]);

            foreach ($finder->find($sink->args, fn (Node $node): bool => $node instanceof Node\Scalar\String_ || $node instanceof Node\InterpolatedStringPart) as $string) {
                if (! in_array(spl_object_id($string), $within, true)
                    && preg_match('/[A-Za-z]{2,} [A-Za-z]{2,}/', $string->value) === 1) {
                    $missed[] = "{$path}:{$string->getStartLine()} {$string->value}";
                }
            }
        }
    }

    expect($missed)->toBe([]);
});

it('answers in the language of the person asking, and tokens in English', function () {
    config(['app.debug' => true]);
    app()->forgetInstance('translator');
    Route::middleware('web')->get('/api/__message', fn () => __('The storage ":storage" does not have enough disk space available.', ['storage' => 'local']));
    $user = User::factory()->create(['locale' => Locales::PSEUDO]);
    $token = app(CreateAccountTokenService::class)->handle($user, 'cli', ['servers:read'])->plainTextToken;

    $this->withToken($token)->get('/api/__message')
        ->assertContent('The storage "local" does not have enough disk space available.');

    $this->flushHeaders()->actingAs($user)->get('/api/__message')
        ->assertContent('Ţĥē śţōŕàĝē "local" ďōēś ńōţ ĥàvē ēńōũĝĥ ďĩśk śpàćē àvàĩĺàbĺē.');
});

it('accents every kind of message in the pseudo-locale and keeps its placeholders', function () {
    $base = app('translator');
    $translator = new PseudoTranslator($base->getLoader(), 'en_XA');
    $translator->setFallback('en');

    expect($translator->get('auth.failed'))->not->toBe(__('auth.failed'))
        ->and($translator->get('validation.required'))->toContain(':attribute')
        ->and($translator->choice(':count day|:count days', 1))->toBe('1 ďàŷ')
        ->and($translator->choice(':count day|:count days', 3))->toBe('3 ďàŷś')
        // How the validator finds out that a rule has no message of its own.
        ->and($translator->get('validation.custom.email.required'))->toBe('validation.custom.email.required');
});

it('writes an email in the recipient’s language', function () {
    config(['app.debug' => true]);
    app()->forgetInstance('translator');
    $user = User::factory()->create(['name' => 'Ada', 'locale' => Locales::PSEUDO]);

    app()->setLocale($user->preferredLocale());
    $message = (new PasswordResetRequested('deadbeef'))->toMail($user);

    expect($message->subject)->toStartWith('Ŕēśēţ ŷōũŕ')
        ->and($message->render())
        ->toContain('lang="en-XA"')
        ->toContain("Ĥēĺĺō \u{2068}Ada\u{2069},")
        ->toContain('60 mĩńũţēś');
});
