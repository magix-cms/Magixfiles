<?php
declare(strict_types=1);

namespace Plugins\Magixfiles\src;

/*
 * This file is part of MAGIX CMS.
 * Copyright (C) 2008 - 2026 Gerits Aurelien (Magix CMS).
 * License: GPLv3
 */

use App\Frontend\Controller\BaseController;
use Plugins\Magixfiles\db\FilesFrontDb;
use Magepattern\Component\Tool\SmartyTool;
use Magepattern\Component\HTTP\Session;
use App\Component\Db\PluginDb;

class FrontendController extends BaseController
{
    private const TOKEN_TTL = 7200; // Validité du lien signé : 2 heures

    private static array $targetsCache = [];
    private static ?array $sessionIdentity = null;

    /**
     * Contrôleur de téléchargement et streaming sécurisé (/fr/magixfiles?action=download&id=X)
     */
    public function run(): void
    {
        $action = $_GET['action'] ?? 'download';
        $idFile = (int)($_GET['id'] ?? 0);

        if ($idFile <= 0) {
            $this->denyAccess('Fichier introuvable.');
        }

        $db = new FilesFrontDb();
        $file = $db->getFileById($idFile);

        if (!$file || $file['visibility_file'] === 'draft') {
            $this->denyAccess('Ce fichier n\'est pas disponible.');
        }

        $identity = self::getSessionIdentity();
        $isAdminRequest = $identity['is_admin'];

        // Vérification stricte d'accès si le fichier est privé
        if ($file['visibility_file'] === 'private') {
            $hasAccess = self::userHasAccessToPrivateItem($file['item_type'], (int)$file['item_id']);

            // Secours mobile (DownloadManager Android, WebView, lecteur audio iOS, session expirée) :
            // validation par token HMAC signé + revérification de l'achat en base de données
            if (!$hasAccess) {
                $tokenStatus = self::validateSignedToken($idFile, $file['item_type'], (int)$file['item_id']);
                if ($tokenStatus === 'admin') {
                    $hasAccess = true;
                    $isAdminRequest = true;
                } elseif ($tokenStatus === 'client') {
                    $hasAccess = true;
                } else {
                    $this->logAccessFailure($idFile, $identity, $tokenStatus);

                    // Si le client n'a simplement plus de session active, redirection vers la connexion
                    // au lieu d'un 403 brutal (sauf en streaming audio)
                    if ($identity['id_account'] <= 0 && $action !== 'stream') {
                        $iso = strtolower((string)($this->currentLang['iso_lang'] ?? 'fr'));
                        header('Location: /' . $iso . '/magixaccount/login?expired=1');
                        exit;
                    }

                    $this->denyAccess('Accès réservé aux clients ayant acquis ce contenu.');
                }
            }
        }

        $filePath = ROOT_DIR . 'upload' . DS . 'magixfiles' . DS . $file['item_type'] . DS . $file['item_id'] . DS . $file['file_name'];

        if (!file_exists($filePath) || !is_file($filePath)) {
            $this->denyAccess('Le fichier physique est introuvable sur le serveur.');
        }

        // Ne comptabilise pas le streaming ni les téléchargements effectués par un administrateur
        if ($action !== 'stream' && !$isAdminRequest) {
            $db->incrementDownloadCount($idFile);
        }

        $this->serveFile($filePath, $file['title_file'] . '.' . $file['file_ext'], $action === 'stream');
    }

    /**
     * Lit une seule fois l'identité front/admin en session et libère immédiatement le verrou PHP.
     *
     * @return array{id_account: int, is_admin: bool}
     */
    private static function getSessionIdentity(): array
    {
        if (self::$sessionIdentity !== null) {
            return self::$sessionIdentity;
        }

        $session = new Session(true, 'magix_sess_id');
        $session->start();

        $idAccount = (int)$session->get('id_account');
        $idAdmin   = (int)$session->get('id_admin');
        $keyAdmin  = (string)($session->get('keyuniqid_admin') ?? '');

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        self::$sessionIdentity = [
            'id_account' => $idAccount,
            'is_admin'   => ($idAdmin > 0 && $keyAdmin !== ''),
        ];

        return self::$sessionIdentity;
    }

    /**
     * Vérifie si l'utilisateur connecté possède le produit via Magixcartpay
     * ou est un administrateur connecté au back-office.
     */
    public static function userHasAccessToPrivateItem(string $itemType, int $itemId): bool
    {
        $identity = self::getSessionIdentity();

        if ($identity['is_admin']) {
            return true;
        }

        if ($identity['id_account'] <= 0) {
            return false;
        }

        if ($itemType === 'product' && class_exists('\Plugins\Magixcartpay\db\MagixcartpayFrontDb')) {
            $cartDb = new \Plugins\Magixcartpay\db\MagixcartpayFrontDb();
            return $cartDb->hasPurchasedProduct($identity['id_account'], $itemId);
        }

        return false;
    }

    /**
     * Clé secrète serveur pour signer les liens privés temporaires.
     * Recommandé : définir une constante MAGIXFILES_SECRET dédiée dans la configuration du site.
     */
    private static function getDownloadSecret(): string
    {
        if (defined('MAGIXFILES_SECRET') && MAGIXFILES_SECRET !== '') {
            return (string)MAGIXFILES_SECRET;
        }

        $entropy = ROOT_DIR . '|' . __FILE__;
        foreach (['MP_DBPASSWORD', 'M_DBPASS', 'DB_PASS', 'DB_PASSWORD'] as $const) {
            if (defined($const)) {
                $entropy .= '|' . (string)constant($const);
            }
        }

        return hash('sha256', 'magixfiles_hmac_v1|' . $entropy);
    }

    /**
     * Génère les paramètres signés (&uid=...&exp=...&sig=...) pour un fichier privé
     */
    private static function buildSignedQuery(int $idFile, int $uid, int $ttl = self::TOKEN_TTL): string
    {
        $exp = time() + $ttl;
        $payload = $idFile . '|' . $uid . '|' . $exp;
        $sig = hash_hmac('sha256', $payload, self::getDownloadSecret());

        return '&uid=' . $uid . '&exp=' . $exp . '&sig=' . $sig;
    }

    /**
     * Valide un lien signé HMAC et revérifie l'achat en base de données.
     *
     * @return string 'admin'|'client'|'no_token'|'expired'|'invalid_sig'|'not_purchased'
     */
    private static function validateSignedToken(int $idFile, string $itemType, int $itemId): string
    {
        $uid = isset($_GET['uid']) ? (int)$_GET['uid'] : 0;
        $exp = isset($_GET['exp']) ? (int)$_GET['exp'] : 0;
        $sig = isset($_GET['sig']) ? (string)$_GET['sig'] : '';

        if ($uid === 0 || $exp <= 0 || $sig === '') {
            return 'no_token';
        }

        if ($exp < time()) {
            return 'expired';
        }

        $expected = hash_hmac('sha256', $idFile . '|' . $uid . '|' . $exp, self::getDownloadSecret());
        if (!hash_equals($expected, $sig)) {
            return 'invalid_sig';
        }

        // Marqueur administrateur signé
        if ($uid === -1) {
            return 'admin';
        }

        // Client : on revérifie l'achat en base (couvre aussi une commande annulée après coup)
        if ($uid > 0 && $itemType === 'product' && class_exists('\Plugins\Magixcartpay\db\MagixcartpayFrontDb')) {
            $cartDb = new \Plugins\Magixcartpay\db\MagixcartpayFrontDb();
            if ($cartDb->hasPurchasedProduct($uid, $itemId)) {
                return 'client';
            }
        }

        return 'not_purchased';
    }

    private function logAccessFailure(int $idFile, array $identity, string $tokenStatus): void
    {
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'unknown'), 0, 180);
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'unknown');
        error_log(sprintf(
            '[Magixfiles] Refus téléchargement file=%d id_account=%d is_admin=%d token=%s host=%s ua="%s"',
            $idFile,
            (int)$identity['id_account'],
            $identity['is_admin'] ? 1 : 0,
            $tokenStatus,
            $host,
            $ua
        ));
    }

    /**
     * Sert un fichier en téléchargement ou en streaming audio optimisé (Support HTTP 206 Range + Chunks)
     */
    private function serveFile(string $filePath, string $downloadName, bool $inlineStream = false): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $fileSize = filesize($filePath);
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $filePath) ?: 'application/octet-stream';
        finfo_close($finfo);

        $disposition = $inlineStream ? 'inline' : 'attachment';
        $safeDownloadName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $downloadName);

        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . $disposition . '; filename="' . $safeDownloadName . '"');
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, max-age=0, must-revalidate');

        $start = 0;
        $end = $fileSize - 1;

        if ($inlineStream && isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d+)-(\d*)/', $_SERVER['HTTP_RANGE'], $matches)) {
            $start = (int)$matches[1];
            if ($matches[2] !== '') {
                $end = (int)$matches[2];
            }

            if ($start > $end || $start >= $fileSize || $end >= $fileSize) {
                http_response_code(416);
                header("Content-Range: bytes */{$fileSize}");
                exit;
            }

            http_response_code(206);
            header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
        } else {
            http_response_code(200);
        }

        $length = $end - $start + 1;
        header('Content-Length: ' . $length);

        $fp = fopen($filePath, 'rb');
        if ($fp === false) {
            exit;
        }

        if ($start > 0) {
            fseek($fp, $start);
        }

        $chunkSize = 8192;
        $bytesRemaining = $length;

        while (!feof($fp) && $bytesRemaining > 0 && connection_status() === CONNECTION_NORMAL) {
            $readLength = min($chunkSize, $bytesRemaining);
            $buffer = fread($fp, $readLength);
            if ($buffer === false) {
                break;
            }
            echo $buffer;
            flush();
            $bytesRemaining -= strlen($buffer);
        }

        fclose($fp);
        exit;
    }

    private function denyAccess(string $message): void
    {
        http_response_code(403);
        die($message);
    }

    // ==========================================
    // 1. LAYOUT DYNAMIQUE (FICHIERS PUBLICS)
    // ==========================================

    public static function renderWidget(array $params = []): string
    {
        if (empty(self::$targetsCache)) {
            $pluginDb = new PluginDb();
            self::$targetsCache = $pluginDb->getPluginTargets('Magixfiles');
        }

        if (empty(self::$targetsCache)) return '';

        $hookName = $params['name'] ?? '';

        if ($hookName === 'displayPageBottom') {
            if (empty(self::$targetsCache['pages'])) return '';
            return self::processRender($params, 'pages', 'id_pages', 'public');
        }
        if ($hookName === 'displayAboutBottom') {
            if (empty(self::$targetsCache['about'])) return '';
            return self::processRender($params, 'about', 'id_about', 'public');
        }
        if ($hookName === 'displayProductExtraContent') {
            if (empty(self::$targetsCache['product'])) return '';
            return self::processRender($params, 'product', 'id_product', 'public');
        }
        if ($hookName === 'displayCategoryBottom') {
            if (empty(self::$targetsCache['category'])) return '';
            return self::processRender($params, 'category', 'id_cat', 'public');
        }
        if ($hookName === 'displayNewsBottom') {
            if (empty(self::$targetsCache['news'])) return '';
            return self::processRender($params, 'news', 'id_news', 'public');
        }

        return '';
    }

    // ==========================================
    // 2. HOOK MANUEL (FICHIERS PRIVÉS DÉBLOQUÉS)
    // ==========================================

    public static function renderPrivateFiles(array $params = []): string
    {
        if (empty(self::$targetsCache)) {
            $pluginDb = new PluginDb();
            self::$targetsCache = $pluginDb->getPluginTargets('Magixfiles');
        }

        if (empty(self::$targetsCache['product'])) return '';

        return self::processRender($params, 'product', 'id_product', 'private');
    }

    /**
     * Méthode métier de rendu (Public et Privé)
     */
    private static function processRender(array $params, string $module, string $idKey, string $visibility = 'public'): string
    {
        try {
            $view = SmartyTool::getInstance('front');

            $langData = $view->getTemplateVars('current_lang') ?: $view->getTemplateVars('lang') ?: ['id_lang' => 1, 'iso_lang' => 'fr'];
            $idLang = (int)($langData['id_lang'] ?? 1);
            $iso = strtolower((string)($langData['iso_lang'] ?? 'fr'));

            $id = (int)($params[$idKey] ?? 0);
            if ($id === 0) return '';

            $db = new FilesFrontDb();
            $items = ($visibility === 'private')
                ? $db->getPrivateFiles($module, $id)
                : $db->getPublicFiles($module, $id);

            if (empty($items)) return '';

            $template = ROOT_DIR . 'plugins' . DS . 'Magixfiles' . DS . 'views' . DS . 'front' . DS . 'widget.tpl';
            if (!file_exists($template)) return '';

            // URL relative : reste toujours sur le même domaine (www ou non) et protocole que la session
            $actionBaseUrl = '/' . $iso . '/magixfiles';

            // En mode privé, on signe chaque lien avec un token temporaire lié à l'utilisateur courant
            if ($visibility === 'private') {
                $identity = self::getSessionIdentity();
                $uid = $identity['is_admin'] ? -1 : $identity['id_account'];

                foreach ($items as &$item) {
                    $item['token_query'] = ($uid !== 0)
                        ? self::buildSignedQuery((int)$item['id_file_item'], $uid)
                        : '';
                }
                unset($item);
            } else {
                foreach ($items as &$item) {
                    $item['token_query'] = '';
                }
                unset($item);
            }

            $view->assign('mf_widget_data', [
                'module'     => $module,
                'visibility' => $visibility,
                'items'      => $items,
                'action_url' => $actionBaseUrl
            ]);

            // JAMAIS de cache Smarty pour les fichiers privés (chaque client reçoit ses propres tokens)
            if ($visibility === 'private') {
                $oldCaching = $view->caching;
                $view->caching = 0;
                $html = $view->fetch($template);
                $view->caching = $oldCaching;
                return $html;
            }

            $cacheId = 'magixfiles_' . $visibility . '_' . $module . '_' . $id . '_' . $idLang;
            return $view->fetch($template, $cacheId);

        } catch (\Throwable $e) {
            return '';
        }
    }
}