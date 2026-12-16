<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require APP_ROOT . '/src/auth.php';

send_security_headers();
header('X-Robots-Tag: noindex, nofollow, noarchive');

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

auth_validate_session();
if ((int) (current_user()['id'] ?? 0) <= 0) {
    $_SESSION['auth_return_to'] = 'wiki/';
    redirect('?auth=login');
}

$guide = require __DIR__ . '/guide.php';
$client = App\ClientPortalAccess::isClientRole((string) (current_user()['type'] ?? ''));
$topics = array_filter($guide['topics'], static fn (array $topic): bool => !$client || empty($topic['internal']));
$questions = array_filter($guide['questions'], static fn (array $question): bool => !$client || empty($question['internal']));
$search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 120) : '';
$normalize = static fn (string $value): string => strtr(mb_strtolower($value), [
    'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
]);
$terms = preg_split('/\s+/u', $normalize($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
$matches = static function (string $text) use ($terms, $normalize): bool {
    $text = $normalize($text);
    foreach ($terms as $term) {
        if (!str_contains($text, $term)) {
            return false;
        }
    }
    return true;
};
if ($terms !== []) {
    foreach ($topics as $id => $topic) {
        $topics[$id]['sections'] = array_filter($topic['sections'], static fn (array $section): bool =>
            $matches(implode(' ', [$topic['title'], $section['title'], ...($section['paragraphs'] ?? []), ...($section['steps'] ?? [])])));
        if ($topics[$id]['sections'] === []) {
            unset($topics[$id]);
        }
    }
    $questions = array_filter($questions, static fn (array $question): bool =>
        $matches($question['title'] . ' ' . $question['answer']));
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Wiki · Sistema 14</title>
    <link rel="icon" href="<?= e(app_url('assets/favicon.ico')) ?>">
    <script src="<?= e(app_url(versioned_asset('assets/theme.js'))) ?>"></script>
    <link rel="stylesheet" href="<?= e(app_url(versioned_asset('assets/theme.css'))) ?>">
    <link rel="stylesheet" href="<?= e(app_url(versioned_asset('assets/wiki.css'))) ?>">
</head>
<body>
    <a class="wiki-skip" href="#contenido">Ir al contenido</a>
    <header class="wiki-bar">
        <div class="wiki-bar-inner">
            <div class="wiki-brand"><span class="s14-mark"><img src="<?= e(app_url('assets/logo-s14.png')) ?>" alt=""></span> <span>Sistema 14</span></div>
            <a href="<?= e(app_url('/')) ?>">Ir al sistema</a>
        </div>
    </header>
    <main id="contenido" class="wiki-shell">
        <header class="wiki-intro">
            <h1>Wiki de Sistema 14</h1>
            <p><?= $client ? 'Consulta tu cartera, tus facturas y tus complementos de pago.' :
                'Guía para consultar carteras, registrar movimientos y emitir documentos de facturación.' ?></p>
            <form class="wiki-search" method="get" action="<?= e(app_url('wiki/')) ?>" role="search">
                <label for="wiki-search">Buscar en la wiki</label>
                <div>
                    <input type="search" id="wiki-search" name="q" value="<?= e($search) ?>" maxlength="120" placeholder="Ej. saldo pendiente">
                    <button type="submit">Buscar</button>
                    <?php if ($search !== ''): ?><a href="<?= e(app_url('wiki/')) ?>">Limpiar</a><?php endif; ?>
                </div>
            </form>
        </header>

        <?php if ($topics === [] && $questions === []): ?>
            <p class="wiki-empty" role="status">No encontramos resultados para «<?= e($search) ?>». Prueba con el nombre del módulo o una palabra más corta.</p>
        <?php else: ?>
            <div class="wiki-layout">
                <nav class="wiki-nav" aria-label="Temas de la wiki">
                    <h2>Temas</h2>
                    <ul>
                        <?php foreach ($topics as $id => $topic): ?>
                            <li><a href="#<?= e($id) ?>"><?= e($topic['title']) ?></a></li>
                        <?php endforeach; ?>
                        <?php if ($questions !== []): ?><li><a href="#preguntas">Preguntas frecuentes</a></li><?php endif; ?>
                    </ul>
                </nav>
                <div class="wiki-articles">
                    <?php if ($search !== ''): ?><p class="wiki-results" role="status">Resultados para «<?= e($search) ?>»</p><?php endif; ?>
                    <?php foreach ($topics as $id => $topic): ?>
                        <section class="wiki-topic" id="<?= e($id) ?>" aria-labelledby="<?= e($id) ?>-titulo">
                            <h2 id="<?= e($id) ?>-titulo"><?= e($topic['title']) ?></h2>
                            <?php foreach ($topic['sections'] as $section): ?>
                                <h3><?= e($section['title']) ?></h3>
                                <?php foreach ($section['paragraphs'] ?? [] as $paragraph): ?><p><?= e($paragraph) ?></p><?php endforeach; ?>
                                <?php if (!empty($section['steps'])): ?>
                                    <ol><?php foreach ($section['steps'] as $step): ?><li><?= e($step) ?></li><?php endforeach; ?></ol>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </section>
                    <?php endforeach; ?>
                    <?php if ($questions !== []): ?>
                        <section class="wiki-topic wiki-questions" id="preguntas" aria-labelledby="preguntas-titulo">
                            <h2 id="preguntas-titulo">Preguntas frecuentes</h2>
                            <?php foreach ($questions as $question): ?>
                                <details<?= $search !== '' ? ' open' : '' ?>>
                                    <summary><?= e($question['title']) ?></summary>
                                    <p><?= e($question['answer']) ?></p>
                                </details>
                            <?php endforeach; ?>
                        </section>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </main>
</body>
</html>
