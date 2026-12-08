<?php

declare(strict_types=1);

/**
 * Un MailPoet de probă pentru exportator (tools/dev/lib/exporta-proba.php, EXPORTA_PROBA_MAILPOET=1): doar forma API-ului pe care
 * îl cheamă deploy/gazda-veche/exporta.php (containerul, depozitul emailurilor, randatorul, setările), peste tabelele fixturii.
 * Randarea e inventată (`<p>Randat: <subiect></p>`, cu codul `[subscriber:firstname]` lăsat pe loc), ca testul să vadă drumul ei.
 */

namespace MailPoet\Entities {
    final class NewsletterEntity
    {
        public function __construct(private int $id, private string $subiect)
        {
        }

        public function getId(): int
        {
            return $this->id;
        }

        public function getSubject(): string
        {
            return $this->subiect;
        }
    }
}

namespace MailPoet\Newsletter {
    use MailPoet\Entities\NewsletterEntity;

    final class NewslettersRepository
    {
        public function findOneById(int $id): ?NewsletterEntity
        {
            $q = \exporta_proba_db()->prepare('SELECT id, subject FROM `' . $GLOBALS['wpdb']->prefix . 'mailpoet_newsletters` WHERE id = ?');
            $q->execute([$id]);
            $r = $q->fetch(\PDO::FETCH_ASSOC);
            return $r === false ? null : new NewsletterEntity((int) $r['id'], (string) $r['subject']);
        }
    }

    final class ShareVisibility
    {
        public function canShare(NewsletterEntity $n): bool
        {
            return true;
        }
    }

    final class Url
    {
        public function getPublicShareIdentifier(NewsletterEntity $n): string
        {
            $q = \exporta_proba_db()->prepare('SELECT hash FROM `' . $GLOBALS['wpdb']->prefix . 'mailpoet_newsletters` WHERE id = ?');
            $q->execute([$n->getId()]);
            return (string) $q->fetchColumn() . '-' . 'campania-' . $n->getId();
        }
    }
}

namespace MailPoet\Newsletter\Renderer {
    use MailPoet\Entities\NewsletterEntity;

    final class Renderer
    {
        /** @return array{html: string, text: string} */
        public function render(NewsletterEntity $n): array
        {
            return ['html' => '<p>Randat: ' . htmlspecialchars($n->getSubject()) . ' [subscriber:firstname]</p>', 'text' => 'Randat: ' . $n->getSubject()];
        }
    }
}

namespace MailPoet\Settings {
    final class SettingsController
    {
        public function get(string $cale, mixed $implicit = null): mixed
        {
            $parti = explode('.', $cale);
            $q = \exporta_proba_db()->prepare('SELECT value FROM `' . $GLOBALS['wpdb']->prefix . 'mailpoet_settings` WHERE name = ?');
            $q->execute([array_shift($parti)]);
            $v = $q->fetchColumn();
            if ($v === false) {
                return $implicit;
            }
            $v = @unserialize((string) $v, ['allowed_classes' => false]);
            foreach ($parti as $p) {
                if (!is_array($v) || !array_key_exists($p, $v)) {
                    return $implicit;
                }
                $v = $v[$p];
            }
            return $v;
        }
    }
}

namespace MailPoet\DI {
    final class ContainerWrapper
    {
        private static ?self $eu = null;

        public static function getInstance(): self
        {
            return self::$eu ??= new self();
        }

        public function get(string $clasa): object
        {
            return new $clasa();
        }
    }
}
