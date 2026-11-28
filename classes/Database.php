<?php
/**
 * Database Connection Class
 * Singleton pattern for PDO connection management
 */
class Database {
    private static $instance = null;
    private $pdo;
    
    private function __construct() {
        // Credentials live ONLY in config.php (gitignored, never pushed).
        // Reuse the connection config.php already opened; if it hasn't been
        // loaded yet, load it now. config.php itself stops with a JSON error
        // if the database login fails.
        if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
            $this->pdo = $GLOBALS['pdo'];
            return;
        }
        require_once __DIR__ . '/../config.php';
        if (isset($pdo) && $pdo instanceof PDO) {
            $this->pdo = $pdo;
        } elseif (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
            $this->pdo = $GLOBALS['pdo'];
        } else {
            error_log('Database Connection Error: config.php did not provide $pdo');
            throw new Exception("Database connection failed");
        }
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    // Convenience alias used across the codebase (api.php, AuctionLogic, Auth)
    public static function connect() {
        return self::getInstance()->getConnection();
    }

    public function getConnection() {
        return $this->pdo;
    }
    
    private function __clone() {}
    public function __wakeup() {
        throw new Exception("Cannot unserialize singleton");
    }
}