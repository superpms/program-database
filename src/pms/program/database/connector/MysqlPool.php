<?php

namespace pms\program\database\connector;

use Swoole\ConnectionPool;
use think\db\connector\Mysql as MysqlConnector;

class MysqlPool extends MysqlConnector{


    /**
     * @var ConnectionPool[] $pool
     */
    protected array $pool = [];

    /**
     * 池内连接的状态：dsn 归属连接池，expire_at 闲置到期时间，broken 是否断线。连接销毁后对应记录自动移除。
     * @var \WeakMap<\PDO, array{dsn: string, expire_at: int, broken: bool}> $states
     */
    protected \WeakMap $states;

    public function __construct(array $config = [])
    {
        $this->states = new \WeakMap();
        parent::__construct($config);
    }

    protected function createPdo($dsn, $username, $password, $params)
    {
        if (!isset($this->pool[$dsn])) {
            $this->pool[$dsn] = new ConnectionPool(function ()use($dsn, $username, $password, $params){
                return parent::createPdo($dsn, $username, $password, $params);
            },$this->config['pool_count'] ?? 64);
        }
        return $this->getRealPdo($dsn);
    }

    /**
     * 获取存活的PDO连接
     * @param $dsn
     * @return mixed
     */
    protected function getRealPdo($dsn):\PDO{
        /**
         * @var \PDO $pdo
         */
        $pdo = $this->pool[$dsn]->get();
        if (isset($this->states[$pdo]) && $this->states[$pdo]['expire_at'] <= time()) {
            // 闲置过期的连接按坏连接协议归还null，池会丢弃它并补建新连接
            $this->pool[$dsn]->put(null);
            return $this->getRealPdo($dsn);
        }
        $this->states[$pdo] = [
            'dsn' => $dsn,
            'expire_at' => time() + (($this->config['pool_wait_idle_time'] ?? 28800) - 10),
            'broken' => false,
        ];
        return $pdo;
    }

    /**
     * 断线判定：命中断线特征时给当前连接标记坏连接，归还环节据此丢弃而不是放回池中复用。
     */
    protected function isBreak($e): bool
    {
        $break = parent::isBreak($e);
        if ($break && $this->linkID instanceof \PDO) {
            $this->states[$this->linkID]['broken'] = true;
        }
        return $break;
    }

    public function close(): void
    {
        foreach ($this->links as $link) {
            // 坏连接按协议归还null触发丢弃与补建，健康连接正常归还复用
            $state = $this->states[$link];
            $this->pool[$state['dsn']]->put($state['broken'] ? null : $link);
        }
        parent::close();
    }
}
