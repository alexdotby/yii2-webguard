<?php

/**
 * Минимальные заглушки Yii-классов для автономной проверки WebGuard.
 *
 * Нужны ТОЛЬКО для smoke-прогонов вне установленного Yii2.
 * В реальном приложении не используются.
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

    /**
     * Реализуется компонентом Webguard (bootstrap приложения).
     * Нужен, чтобы класс Webguard вообще загружался в тестах.
     */
    interface BootstrapInterface
    {
        public function bootstrap($app);
    }
}

namespace yii\caching {
    class TagDependency
    {
        public $tags = [];

        public function __construct(array $config = [])
        {
            $this->tags = isset($config['tags']) ? $config['tags'] : [];
        }

        public static function invalidate($cache, $tags)
        {
        }
    }
}

namespace yii\web {
    class Cookie
    {
        const SAME_SITE_LAX = 'Lax';
        const SAME_SITE_STRICT = 'Strict';
        const SAME_SITE_NONE = 'None';

        public $name = '';
        public $value = '';
        public $expire = 0;
        public $path = '/';
        public $domain = '';
        public $secure = false;
        public $httpOnly = true;
        public $sameSite = self::SAME_SITE_LAX;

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

        public function getCache()
        {
            return $this->cache;
        }

        public function getRequest()
        {
            return new StubRequest();
        }

        public function getDb()
        {
            throw new RuntimeException('DB не должна использоваться в smoke-прогоне');
        }
    }

    class StubRequest
    {
        public function getIsConsoleRequest()
        {
            return true;
        }
    }

    /**
     * Минимальный DI-контейнер: в настоящем Yii это yii\di\Container,
     * доступный как Yii::$container. Нужен тестам, которые зовут код через
     * Yii::$container->get() (например, диагностика в webguard/doctor).
     */
    class StubContainer
    {
        private $definitions = [];

        public function set($class, $definition)
        {
            $this->definitions[$class] = $definition;
        }

        public function setSingleton($class, $definition)
        {
            $this->definitions[$class] = $definition;
        }

        public function has($class, $checkInstance = false)
        {
            return isset($this->definitions[$class]);
        }

        public function get($class, $params = [], $config = [])
        {
            if (isset($this->definitions[$class])) {
                $definition = $this->definitions[$class];

                return is_callable($definition) ? call_user_func($definition) : $definition;
            }

            return new $class();
        }
    }

    class Yii
    {
        public static $app = null;
        public static $aliases = ['@webroot' => 'C:/DSH/test/web'];
        public static $container = null;

        public static function getAlias($alias, $throwException = true)
        {
            return isset(self::$aliases[$alias]) ? self::$aliases[$alias] : false;
        }

        public static function setAlias($alias, $path)
        {
            self::$aliases[$alias] = $path;
        }
    }

    Yii::$app       = new StubApp();
    Yii::$container = new StubContainer();
}
