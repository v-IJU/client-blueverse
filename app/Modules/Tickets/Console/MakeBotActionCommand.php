<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * php artisan make:bot-action OrderStatus
 *   → app/Bot/OrderStatusAction.php, ready to fill in. It shows up in the bot builder at once
 *     ("Run a project action"), no registration needed. WEBSITE_CHAT.md §12.
 */
class MakeBotActionCommand extends Command
{
    protected $signature = 'make:bot-action {name : e.g. OrderStatus} {--force : Overwrite the file}';

    protected $description = 'Create a chat bot project action (a live lookup, e.g. order status)';

    public function handle(): int
    {
        $base = Str::studly(preg_replace('/Action$/', '', (string) $this->argument('name')) ?? '');
        if ($base === '') {
            $this->error('Give a name, e.g. php artisan make:bot-action OrderStatus');

            return self::FAILURE;
        }
        $class = $base.'Action';
        $path = app_path("Bot/{$class}.php");

        if (is_file($path) && ! $this->option('force')) {
            $this->error("app/Bot/{$class}.php already exists (use --force to overwrite).");

            return self::FAILURE;
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, strtr($this->stub(), [
            '{{class}}' => $class,
            '{{key}}' => Str::kebab($base),
            '{{label}}' => Str::headline($base),
        ]));

        $this->components->info("Created app/Bot/{$class}.php");
        $this->line('  1. Fill in fields() and handle().');
        $this->line('  2. Admin › Integrations › Website chat › Bot › + Button › "Run a project action" › '.Str::headline($base).'.');
        $this->line('  3. Try it in the Live preview on that page.');

        return self::SUCCESS;
    }

    private function stub(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Bot;

use App\Modules\Tickets\Support\Bot\ChatBotAction;

/**
 * Chat bot lookup: "{{label}}". Shows up in the bot builder as a "Run a project action" choice.
 * Guide: WEBSITE_CHAT.md §12.
 */
class {{class}} implements ChatBotAction
{
    /** Unique id saved on the button. Don't change it after buttons use it. */
    public function key(): string
    {
        return '{{key}}';
    }

    /** Name in the bot builder. */
    public function label(): string
    {
        return '{{label}}';
    }

    /** What the bot asks. type: text, email, tel, number, textarea. Max 10. */
    public function fields(): array
    {
        return [
            ['name' => 'number', 'label' => 'Order number', 'required' => true],
            ['name' => 'phone', 'label' => 'Phone number on the order', 'type' => 'tel', 'required' => true],
        ];
    }

    /**
     * The answer, as plain text (new lines are kept, HTML is removed, max 2000 characters).
     * ALWAYS check the details belong together (number AND phone): anyone can type anything.
     *
     * @param  array<string, string>  $fields  trimmed values, keys from fields()
     */
    public function handle(array $fields): string
    {
        // $order = \App\Models\Order::query()
        //     ->where('number', $fields['number'])
        //     ->where('phone', $fields['phone'])
        //     ->first();
        //
        // if (! $order) {
        //     return "We couldn't find an order with that number and phone. Please check both, or talk to a person.";
        // }
        //
        // return "Order {$order->number} is {$order->status}.\nExpected delivery: {$order->eta?->format('d M Y')}.";

        return 'This lookup is not set up yet: fill in handle() in app/Bot/{{class}}.php.';
    }
}

PHP;
    }
}
