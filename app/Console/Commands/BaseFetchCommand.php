<?php

namespace App\Console\Commands;

use App\Enums\MainStatusEnum;
use App\Services\TelegramFetcher;
use App\Support\ApiCache;
use App\Support\Normalizer;
use danog\MadelineProto\API;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

/**
 * Общий цикл для assets:fetch / items:fetch / mobs:fetch.
 *
 * Три режима (одинаковые у всех трёх команд):
 *
 *   (без флагов)      скачать ответ бота -> raw_response -> сразу разобрать в колонки
 *   --download-only   только скачать в raw_response (колонки не трогаем)
 *   --process-only    Telegram не нужен: разобрать уже сохранённые raw_response
 *                     (с --dry-run — только показать, что изменится)
 *
 * Сырой ответ бота всегда хранится в одной колонке — raw_response.
 */
abstract class BaseFetchCommand extends Command
{
    private const RESPONSE_TIMEOUT = 15;
    private const PROCESS_CHUNK = 200;

    /** Опции, одинаковые у всех fetch-команд. Имя команды добавляется в конструкторе. */
    private const SIGNATURE_OPTIONS = '
        {--from=1        : ID с которого начинать}
        {--to=100        : ID по который брать включительно}
        {--chat=         : Username или числовой ID чата}
        {--delay-min=1   : Минимальная задержка в секундах}
        {--delay-max=2   : Максимальная задержка в секундах}
        {--skip-done     : Пропускать уже скачанные (status=ok и есть raw_response)}
        {--download-only : Только скачать ответы в raw_response, без разбора}
        {--process-only  : Только разобрать уже скачанные raw_response (Telegram не нужен)}
        {--dry-run       : С --process-only: показать изменения, ничего не записывая}';

    private bool $interrupted = false;

    public function __construct(protected readonly TelegramFetcher $fetcher)
    {
        // Laravel разбирает $signature в parent::__construct(), поэтому задаём её заранее
        $this->signature   = $this->commandName() . self::SIGNATURE_OPTIONS . $this->extraSignatureOptions();
        $this->description ??= sprintf(
            'Вызывает %s N в Telegram-чате: скачивание в raw_response и/или разбор в колонки',
            $this->botCommand()
        );

        parent::__construct();
    }

    /**
     * Файл-стоп: `touch storage/app/fetch.stop` из другого терминала останавливает fetch после текущего ID.
     * MadelineProto сама перехватывает SIGINT (Ctrl+C), поэтому на сигналы полагаться нельзя.
     */
    private function stopFile(): string
    {
        return storage_path('app/fetch.stop');
    }

    private function checkStopFile(): bool
    {
        if (!$this->interrupted && is_file($this->stopFile())) {
            $this->interrupted = true;
            $this->newLine();
            $this->warn('Найден файл ' . $this->stopFile() . ' — завершение после текущего ID...');
        }

        return $this->interrupted;
    }

    private function setupSignalHandlers(): void
    {
        // Старый стоп-файл от прошлого запуска не должен остановить новый
        @unlink($this->stopFile());

        // Revolt-обработчик: Madeline держит свой SIGINT-хендлер в цикле событий, pcntl_signal его не перебивает
        if (class_exists(\Revolt\EventLoop::class) && defined('SIGINT')) {
            $handler = function () {
                $this->interrupted = true;
                $this->newLine();
                $this->warn('Получен сигнал прерывания. Завершение после текущего ID...');
            };
            try {
                \Revolt\EventLoop::unreference(\Revolt\EventLoop::onSignal(SIGINT, $handler));
                \Revolt\EventLoop::unreference(\Revolt\EventLoop::onSignal(SIGTERM, $handler));
            } catch (\Throwable) {
                // нет поддержки сигналов в этом окружении (например, Windows) — остаётся файл-стоп
            }
        }

        if (!extension_loaded('pcntl')) {
            return;
        }

        pcntl_signal(SIGINT, function () {
            $this->interrupted = true;
            $this->newLine();
            $this->warn('Получен сигнал прерывания. Завершение...');
        });

        pcntl_signal(SIGTERM, function () {
            $this->interrupted = true;
            $this->newLine();
            $this->warn('Получен сигнал завершения. Завершение...');
        });
    }

    // =========================================================================
    // Абстрактные методы — реализуются в наследниках
    // =========================================================================

    /** Имя artisan-команды: 'assets:fetch', 'items:fetch', 'mobs:fetch' */
    abstract protected function commandName(): string;

    /** Дополнительные опции конкретной команды в формате signature, напр. "\n {--foo : ...}". */
    protected function extraSignatureOptions(): string
    {
        return '';
    }

    /** Класс модели: Asset::class, Item::class, Mob::class */
    abstract protected function modelClass(): string;

    /** Команда бота: '/getasset', '/getequip', '/getmob' */
    abstract protected function botCommand(): string;

    /** Текст "не найден": '❗️ Ресурс не найден' */
    abstract protected function notFoundText(): string;

    /**
     * Парсинг ответа бота → массив колонок для update().
     * title === null означает "ответ не разобран": строка пропускается.
     */
    abstract protected function parseResponse(string $text): array;

    /**
     * Последняя правка перед записью (например, normalized_title).
     * $row — текущее состояние строки в БД (до обновления).
     */
    protected function beforeSave(Model $row, array $data): array
    {
        return $data;
    }

    /**
     * normalized_title для ресурсов и предметов.
     * Уже сохранённое значение не трогаем, пока название не изменилось:
     * на нём держатся связи (в т.ч. дроп), а старые значения считались другим способом.
     */
    protected function withResourceNormalizedTitle(Model $row, array $data): array
    {
        $title = $data['title'] ?? null;

        if ($title !== null && ($row->normalized_title === null || $row->title !== $title)) {
            $data['normalized_title'] = Normalizer::resource($title);
        }

        return $data;
    }

    // =========================================================================
    // Точка входа
    // =========================================================================

    protected function handleFetch(): int
    {
        $this->setupSignalHandlers();

        $opts = $this->resolveOptions();

        if (!$this->validateOptions($opts)) {
            return self::FAILURE;
        }

        $result = $opts['processOnly']
            ? $this->runProcess($opts)
            : $this->runDownload($opts);

        // Названия, дроп и компоненты в снимках бестиария и крафта могли измениться: сбрасываем (dry-run данных не меняет)
        if (!($opts['processOnly'] && $opts['dryRun'])) {
            ApiCache::forgetAll();
        }

        return $result;
    }

    // =========================================================================
    // Скачивание (+ разбор, если не --download-only)
    // =========================================================================

    private function runDownload(array $opts): int
    {
        $model = $this->modelClass();
        $total = $opts['to'] - $opts['from'] + 1;

        $this->info(sprintf(
            'Запуск (%s): ID %d..%d, чат: %s',
            $opts['downloadOnly'] ? 'только скачивание' : 'скачивание + разбор',
            $opts['from'],
            $opts['to'],
            $opts['chatName']
        ));

        $mp  = $this->getMadelineProto();
        $bar = $this->createProgressBar($total);

        // --skip-done: пропускаем то, что уже скачано (ok + есть raw_response)
        $completed = [];
        if ($opts['skipDone']) {
            $completed = array_flip(
                $model::where('status', MainStatusEnum::OK)
                    ->whereNotNull('raw_response')
                    ->whereBetween('id', [$opts['from'], $opts['to']])
                    ->pluck('id')
                    ->all()
            );
        }

        try {
            for ($n = $opts['from']; $n <= $opts['to']; $n++) {
                if ($this->checkStopFile()) {
                    break;
                }

                $bar->setMessage((string) $n);

                if (isset($completed[$n])) {
                    $bar->advance();
                    continue;
                }

                $row = $model::updateOrCreate(['id' => $n], ['status' => MainStatusEnum::PROCESS]);

                try {
                    $response = $this->sendCommandAndGetResponse(
                        $mp,
                        $opts['chatName'],
                        $this->botCommand() . ' ' . $n
                    );

                    if ($response === null) {
                        $model::where('id', $n)->update(['status' => MainStatusEnum::ERROR]);
                        $this->newLine();
                        $this->warn('ID ' . $n . ': нет ответа за ' . self::RESPONSE_TIMEOUT . ' сек');
                    } else {
                        $response = trim($response);

                        if (in_array($response, ['', $this->notFoundText()])) {
                            $model::where('id', $n)->update(['status' => MainStatusEnum::EMPTY]);
                        } else {
                            $update = [
                                'raw_response' => $response,
                                'status'       => MainStatusEnum::OK,
                            ];

                            if (!$opts['downloadOnly']) {
                                $update += $this->buildUpdate($row, $response);
                            }

                            $model::where('id', $n)->update($update);
                        }
                    }
                } catch (\Throwable $e) {
                    $model::where('id', $n)->update(['status' => MainStatusEnum::ERROR]);
                    $this->newLine();
                    $this->error('ID ' . $n . ': ' . $e->getMessage());
                }

                $bar->advance();

                if ($n < $opts['to']) {
                    $this->randomDelay($opts['delayMin'], $opts['delayMax']);
                }
            }
        } finally {
            $this->fetcher->disconnect();
        }

        $bar->finish();
        $this->newLine(2);
        @unlink($this->stopFile());

        if ($this->interrupted) {
            $this->warn('Выполнение прервано пользователем.');
            return self::FAILURE;
        }

        $this->info('Готово!');
        return self::SUCCESS;
    }

    // =========================================================================
    // Разбор уже скачанных ответов (--process-only)
    // =========================================================================

    private function runProcess(array $opts): int
    {
        $model = $this->modelClass();
        $dry   = $opts['dryRun'];

        $this->info(sprintf(
            'Разбор raw_response: ID %d..%d%s',
            $opts['from'],
            $opts['to'],
            $dry ? ' [dry-run, в БД ничего не пишется]' : ''
        ));

        $rows = 0;
        $skipped = 0;
        $changedRows = 0;
        $fieldCounts = [];
        $examples = [];

        $model::query()
            ->whereBetween('id', [$opts['from'], $opts['to']])
            ->whereNotNull('raw_response')
            ->where('raw_response', '<>', '')
            ->chunkById(self::PROCESS_CHUNK, function ($chunk) use (
                $model, $dry, &$rows, &$skipped, &$changedRows, &$fieldCounts, &$examples
            ) {
                foreach ($chunk as $row) {
                    if ($this->interrupted) {
                        return false;
                    }

                    $rows++;

                    $data = $this->buildUpdate($row, trim($row->raw_response));
                    if ($data === []) {
                        $skipped++;
                        $this->warn('ID ' . $row->id . ': ответ не разобран, пропущено');
                        continue;
                    }

                    // ответ есть и разобран -> статус ok
                    $data['status'] = MainStatusEnum::OK;

                    $changed = [];
                    foreach ($data as $field => $value) {
                        $old = $row->getRawOriginal($field);
                        if ($this->scalar($old) !== $this->scalar($value)) {
                            $changed[$field] = $value;
                            $fieldCounts[$field] = ($fieldCounts[$field] ?? 0) + 1;
                            if (count($examples[$field] ?? []) < 3) {
                                $examples[$field][] = sprintf(
                                    'id %d: %s → %s',
                                    $row->id,
                                    $this->short($old),
                                    $this->short($value)
                                );
                            }
                        }
                    }

                    if ($changed !== []) {
                        $changedRows++;
                        if (!$dry) {
                            $model::where('id', $row->id)->update($changed);
                        }
                    }
                }

                return true;
            });

        $this->newLine();
        $this->table(
            ['ответов', 'строк с изменениями', 'пропущено'],
            [[$rows, $changedRows, $skipped]]
        );

        if ($fieldCounts !== []) {
            arsort($fieldCounts);
            $this->line('Изменения по полям:');
            foreach ($fieldCounts as $field => $count) {
                $this->line(sprintf('  %-18s %d', $field, $count));
                foreach ($examples[$field] as $example) {
                    $this->line('      ' . $example);
                }
            }
        }

        $this->info($dry ? 'dry-run: БД не изменена.' : 'Готово!');

        return $this->interrupted ? self::FAILURE : self::SUCCESS;
    }

    // =========================================================================
    // Общие хелперы
    // =========================================================================

    /** parseResponse + beforeSave. Пустой массив — ответ не разобран. */
    protected function buildUpdate(Model $row, string $text): array
    {
        $data = $this->parseResponse($text);

        if (array_key_exists('title', $data) && $data['title'] === null) {
            return [];
        }

        return $this->beforeSave($row, $data);
    }

    protected function resolveOptions(): array
    {
        return [
            'from'         => (int) $this->option('from'),
            'to'           => (int) $this->option('to'),
            'chatName'     => $this->option('chat') ?: config('parser.telegram.epsilon_bot_chat_name'),
            'delayMin'     => (int) $this->option('delay-min'),
            'delayMax'     => (int) $this->option('delay-max'),
            'skipDone'     => (bool) $this->option('skip-done'),
            'downloadOnly' => (bool) $this->option('download-only'),
            'processOnly'  => (bool) $this->option('process-only'),
            'dryRun'       => (bool) $this->option('dry-run'),
        ];
    }

    protected function validateOptions(array $opts): bool
    {
        if ($opts['downloadOnly'] && $opts['processOnly']) {
            $this->error('--download-only и --process-only взаимоисключающие');
            return false;
        }

        if ($opts['dryRun'] && !$opts['processOnly']) {
            $this->error('--dry-run работает только вместе с --process-only');
            return false;
        }

        if (!$opts['processOnly'] && !$opts['chatName']) {
            $this->error('Укажите --chat или пропишите TELEGRAM_EPSILON_CHAT_ID в .env');
            return false;
        }

        if ($opts['from'] > $opts['to']) {
            $this->error('--from не может быть больше --to');
            return false;
        }

        return true;
    }

    /** Приведение значения к строке для сравнения "было → стало". */
    private function scalar(mixed $value): ?string
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }

    private function short(mixed $value): string
    {
        $value = $this->scalar($value);

        return $value === null
            ? '∅'
            : mb_strimwidth(str_replace("\n", '⏎', $value), 0, 50, '…');
    }

    protected function getMadelineProto(): API
    {
        return $this->fetcher->getApi();
    }

    protected function createProgressBar(int $total): \Symfony\Component\Console\Helper\ProgressBar
    {
        $bar = $this->output->createProgressBar($total);
        $bar->setFormat(' %current%/%max% [%bar%] %percent:3s%% | ID: %message%');
        $bar->start();
        return $bar;
    }

    protected function randomDelay(int $delayMin, int $delayMax): void
    {
        usleep(rand($delayMin * 1000, $delayMax * 1000) * 1000);
    }

    protected function sendCommandAndGetResponse(API $madelineProto, string|int $chatId, string $command): ?string
    {
        $historyBefore = $madelineProto->messages->getHistory(
            peer: $chatId,
            limit: 1,
        );

        $lastIdBefore = $historyBefore['messages'][0]['id'] ?? 0;

        $madelineProto->messages->sendMessage(
            peer: $chatId,
            message: $command,
        );

        $deadline = time() + self::RESPONSE_TIMEOUT;

        while (time() < $deadline) {
            if ($this->checkStopFile()) {
                return null;
            }

            sleep(1);

            $history = $madelineProto->messages->getHistory(
                peer: $chatId,
                limit: 5,
                min_id: $lastIdBefore,
            );

            if (empty($history['messages'])) {
                continue;
            }

            foreach (array_reverse($history['messages']) as $msg) {
                if ($msg['id'] <= $lastIdBefore || !empty($msg['out'])) {
                    continue;
                }
                return $msg['message'] ?? '';
            }
        }

        return null;
    }
}
