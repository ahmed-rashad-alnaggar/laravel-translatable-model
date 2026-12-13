<?php

use Alnaggar\Laravel\TranslatableModel\HasTranslations;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Benchmark;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Post;

$loader = require __DIR__.'/../vendor/autoload.php';

if (isset($argv[1])) {
    $source = realpath($argv[1]);
    if (! $source || ! is_file($source.'/HasTranslations.php')) {
        throw new InvalidArgumentException('Pass the src directory of a compatible package checkout.');
    }

    $loader->setPsr4('Alnaggar\\Laravel\\TranslatableModel\\', $source);
}

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config([
    'database.default' => 'benchmark',
    'database.connections.benchmark' => ['driver' => 'sqlite', 'database' => ':memory:'],
    'translatable-model.connection' => 'benchmark',
]);
$app->setLocale('en');

(require database_path('migrations/2025_10_14_025745_create_model_translations_table.php'))->up();
Schema::create('posts', static function (Blueprint $table): void {
    $table->id();
    $table->string('slug');
    $table->string('title')->nullable();
    $table->timestamps();
});

foreach (range(1, 100) as $id) {
    Post::create(['slug' => 'post-'.$id, 'title' => 'Title '.$id]);
}

$post = Post::firstOrFail()->loadAllTranslations();
$nested = new Post(['meta' => ['description' => 'Text', 'seo' => ['label' => 'Label']]]);
$scenarios = [
    'ordinary read' => [5000, static fn (): string => $post->slug],
    'translated read' => [5000, static fn (): string => $post->title],
    'nested JSON read' => [1000, static fn (): array => $nested->meta],
    'load post and title' => [60, static fn (): string => Post::findOrFail(1)->title],
    'filter and pluck 100' => [40, static fn (): int => Post::where('title', 'like', 'Title %')->orderBy('title')->pluck('title', 'id')->count()],
];

foreach ([10, 100, 500] as $size) {
    $items = array_map(static fn (int $id): array => ['id' => $id, 'name' => 'Item '.$id], range(1, $size));
    $list = new Post(['items' => $items]);
    $iterations = max(1, intdiv(500, $size));
    $scenarios["read $size items"] = [$iterations, static fn (): array => $list->items];
    $scenarios["rewrite $size items"] = [$iterations, static fn (): Post => $list->setAttribute('items', $items)];
}

printf("PHP %s, Laravel %s, %s\n", PHP_VERSION, $app->version(), (new ReflectionClass(HasTranslations::class))->getFileName());
printf("%-24s %10s %14s %14s\n", 'Scenario', 'Batch size', 'Wall µs/op', 'CPU µs/op');

$cpuTime = static function (): int {
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
        + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
};

foreach ($scenarios as $name => [$iterations, $operation]) {
    $batch = static function () use ($iterations, $operation, $cpuTime): int {
        $start = $cpuTime();
        for ($i = 0; $i < $iterations; $i++) {
            $operation();
        }

        return $cpuTime() - $start;
    };

    $batch();
    $wallSamples = [];
    $cpuSamples = [];
    for ($sample = 0; $sample < 9; $sample++) {
        [$cpu, $wall] = Benchmark::value($batch);
        $wallSamples[] = $wall * 1000 / $iterations;
        $cpuSamples[] = $cpu / $iterations;
    }

    sort($wallSamples);
    sort($cpuSamples);
    printf("%-24s %10d %14.3f %14.3f\n", $name, $iterations, $wallSamples[4], $cpuSamples[4]);
}
