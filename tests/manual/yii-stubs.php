<?php

/**
 * Минимальные заглушки Yii-классов для автономной проверки WebGuard.
 *
 * Нужны ТОЛЬКО для smoke-прогона генератора nginx-конфига вне установленного
 * Yii2. В реальном приложении не используются.
 */

namespace yii\base {
    class Component
    {
        public function __construct(array $config = [])
        {
            foreach ($config as $key => $value) {
                $this->$key = $value;
            }
        }
    }

    class InvalidConfigException extends \Exception
    {
    }
}

namespace yii\caching {
    class TagDependency
    {
        public array $tags = [];

        public function __construct(array $config = [])
        {
            $this->tags = $config['tags'] ?? [];
        }

        public static function invalidate($cache, $tags): void
        {
        }
    }
}

namespace yii\web {
    class Cookie
    {
        public const SAME_SITE_LAX = 'Lax';
        public const SAME_SITE_STRICT = 'Strict';
        public const SAME_SITE_NONE = 'None';

        public string $name = '';
        public string $value = '';
        public int $expire = 0;
        public string $path = '/';
        public string $domain = '';
        public bool $secure = false;
        public bool $httpOnly = true;
        public string $sameSite = self::SAME_SITE_LAX;

        public function __construct(array $config = [])
        {
            foreach ($config as $key => $value) {
                if (property_exists($this, $key)) {
                    $this->$key = $value;
                }
            }
        }
    }
}

namespace {

    class StubApp
    {
        public $cache = null;

        public function getRequest()
        {
            return new class {
                public function getIsConsoleRequest(): bool
                {
                    return true;
                }
            };
        }

        public function getDb()
        {
            throw new RuntimeException('DB не должна использоваться в smoke-прогоне');
        }
    }

    class Yii
    {
        public static ?StubApp $app = null;
        public static array $aliases = ['@webroot' => 'C:/DSH/test/web'];

        public static function getAlias(string $alias, bool $throwException = true)
        {
            return self::$aliases[$alias] ?? false;
        }
    }

    Yii::$app = new StubApp();
}
