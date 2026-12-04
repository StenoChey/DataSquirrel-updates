<?php
if (!defined('ABSPATH')) exit;
/** Only published, non-prerelease GitHub releases with the expected ZIP asset. */
final class DataSquirrel_GitHub_Updater {
    const REPO = 'StenoChey/DataSquirrel-updates';
    const SLUG = 'data-squirrel-utm';
    public static function init() {
        add_filter('update_plugins_github.com', [__CLASS__, 'check'], 10, 4);
    }
    public static function check($update, $plugin_data, $plugin_file, $locales) {
        if ($plugin_file !== plugin_basename(dirname(__DIR__) . '/data-squirrel-utm.php')) return $update;
        $response = wp_safe_remote_get('https://api.github.com/repos/' . self::REPO . '/releases/latest', [
            'timeout' => 10, 'redirection' => 0,
            'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'DataSquirrel-WordPress-Updater'],
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return false;
        $release = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($release) || !empty($release['draft']) || !empty($release['prerelease'])) return false;
        $tag = $release['tag_name'] ?? '';
        if (!is_string($tag) || !preg_match('/^v(\d+\.\d+\.\d+)$/D', $tag, $match)) return false;
        $version = $match[1];
        if (!version_compare($version, DataSquirrel_UTM::VERSION, '>')) return false;
        $name = self::SLUG . '-' . $tag . '.zip';
        $expected = 'https://github.com/' . self::REPO . '/releases/download/' . $tag . '/' . $name;
        foreach (($release['assets'] ?? []) as $asset) {
            if (($asset['name'] ?? '') !== $name || ($asset['browser_download_url'] ?? '') !== $expected || ($asset['state'] ?? '') !== 'uploaded') continue;
            return ['id' => 'https://github.com/' . self::REPO, 'slug' => self::SLUG,
                'version' => $version, 'url' => 'https://github.com/' . self::REPO . '/releases/tag/' . $tag,
                'package' => $expected, 'requires_php' => '7.4'];
        }
        return false;
    }
}
DataSquirrel_GitHub_Updater::init();
