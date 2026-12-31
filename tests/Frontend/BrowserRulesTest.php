<?php

namespace App\Tests\Frontend;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Règles « Navigateur » de CLAUDE.md, vérifiées sur tous les fichiers :
 * pas de script ni de style en ligne (CSP stricte), pas de |raw dans Twig,
 * pas de innerHTML ni de stockage du jeton hors d'IndexedDB en JavaScript.
 */
class BrowserRulesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function templates(): iterable
    {
        yield from self::files(\dirname(__DIR__, 2).'/templates', 'twig');
    }

    /** @return iterable<string, array{string}> */
    public static function scripts(): iterable
    {
        yield from self::files(\dirname(__DIR__, 2).'/public/js', 'js');
    }

    #[DataProvider('templates')]
    public function testTemplateHasNoInlineScriptOrStyle(string $path): void
    {
        $content = (string) file_get_contents($path);

        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $content, 'Script en ligne interdit');
        self::assertDoesNotMatchRegularExpression('/<style\b/i', $content, 'Balise <style> interdite');
        self::assertDoesNotMatchRegularExpression('/\sstyle=/i', $content, 'Attribut style interdit');
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+=/i', $content, 'Gestionnaire d\'événement en ligne interdit');
        self::assertStringNotContainsString('|raw', $content, '|raw interdit');
    }

    #[DataProvider('scripts')]
    public function testScriptUsesSafeDomAndStorage(string $path): void
    {
        $content = (string) file_get_contents($path);

        foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'localStorage', 'sessionStorage'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $content, $forbidden.' interdit');
        }
        foreach (['alert(', 'confirm(', 'prompt('] as $dialog) {
            self::assertDoesNotMatchRegularExpression('/(?<![\w.])'.preg_quote($dialog, '/').'/', $content, 'Fenêtre système interdite : '.$dialog);
        }
    }

    /**
     * Les classes d'état d'avant « Passe seule » (pill prep, ready, served) n'ont plus de style :
     * une pastille qui s'en sert perd sa couleur. Les étapes passent par st-… (order-status.js).
     */
    #[DataProvider('scripts')]
    public function testScriptUsesOnlyCurrentStatusClasses(string $path): void
    {
        $content = (string) file_get_contents($path);

        self::assertDoesNotMatchRegularExpression('/["`\'][^"`\'\n]*\bpill (prep|ready|served|new)\b/', $content, 'Ancienne classe d\'état : utilisez statusClass()');
        self::assertDoesNotMatchRegularExpression('/["`\'] (prep|ready|served)["`\']/', $content, 'Ancienne classe d\'état ajoutée à une ligne');
    }

    /**
     * Écrans de service : le clavier tactile ne s'ouvre que si l'on touche un champ. Chaque focus()
     * est listé ici avec sa cible, toujours un bouton. Exceptions : le code de jumelage, seule action
     * de sa page, et le mot de passe de l'administration.
     */
    public function testServiceScreensNeverFocusAnInputByThemselves(): void
    {
        $root = \dirname(__DIR__, 2);
        $allowed = [
            'kitchen.js' => ['$("kitchen-soldout")'],
            'sold-out-panel.js' => ['this.list.querySelector(`[data-product="${focused}"]`)?'],
            'till.js' => ['$("track-close")', '$("table-ok")', '$("done-next")'],
            'pair.js' => ['codeInput', 'document.getElementById("unpair-cancel")', 'unpairButton'],
            'password-toggle.js' => ['input'],
            'profile-menu.js' => ['menu.querySelector("summary")'],
        ];

        $found = [];
        foreach (self::scripts() as [$path]) {
            preg_match_all('/(\S+)\.focus\(/', (string) file_get_contents($path), $matches);
            if ([] !== $matches[1] && !str_contains($path, '/vendor/')) {
                $found[basename($path)] = $matches[1];
            }
        }
        ksort($found);
        ksort($allowed);
        self::assertSame($allowed, $found, 'Nouveau focus() : vérifiez que sa cible est un bouton, puis ajoutez-le ici');

        // Les cibles autorisées des écrans de service sont bien des boutons
        foreach (['till' => ['track-close', 'table-ok', 'done-next'], 'kitchen' => ['kitchen-soldout']] as $screen => $ids) {
            $html = (string) file_get_contents($root.'/templates/'.$screen.'.html.twig');
            foreach ($ids as $id) {
                self::assertMatchesRegularExpression('/<button\b[^>]*\bid="'.$id.'"/', $html, $id.' doit être un bouton');
            }
        }

        foreach (self::templates() as $name => [$path]) {
            if ('templates/security/login.html.twig' !== $name) {
                self::assertDoesNotMatchRegularExpression('/\sautofocus\b/', (string) file_get_contents($path), 'autofocus interdit : '.$name);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    private static function files(string $directory, string $extension): iterable
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === $extension) {
                yield substr($file->getPathname(), \strlen(\dirname(__DIR__, 2)) + 1) => [$file->getPathname()];
            }
        }
    }
}
