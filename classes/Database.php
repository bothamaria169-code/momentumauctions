<?php
/**
 * Database Connection Class
 * Singleton pattern for PDO connection management
 */
class Database {
    private static $instance = null;
    private $pdo;
    
    private function __construct() {
        // Local dev if under XAMPP or host is localhost (works for web + CLI)
        $isLocalDev = (stripos(__DIR__, 'xampp') !== false)
                   || str_contains($_SERVER['HTTP_HOST'] ?? '', 'localhost')
                   || str_contains($_SERVER['HTTP_HOST'] ?? '', '127.0.0.1');

        $host   = 'localhost';
        $dbname = $isLocalDev ? 'momentum_auction' : 'momentumauctions_database';
        if ($isLocalDev) {
            $username = 'root';
            $password = '';
        } else {
            $username = 'momentumauctions_momentum_user';
            $password = 'DXi8Dvn*!-qY;uXV';
        }

        try {
            $this->pdo = new PDO(
                "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
                $username,
                $password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );
        } catch(PDOException $e) {
            error_log("Database Connection Error: " . $e->getMessage());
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