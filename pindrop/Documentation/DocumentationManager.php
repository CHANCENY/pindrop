<?php

namespace Simp\Pindrop\Documentation;

use Simp\Pindrop\Caching\Cache;
use Simp\Pindrop\Plugin\PluginManager;
use Toolkit\Arr;
use Toolkit\Str;

class DocumentationManager
{
    protected array $docs = [];
    protected array $deep_docs = [];

    public function __construct(PluginManager $pluginManager, Cache $cache)
    {
        $this->init($pluginManager, $cache);
    }

    private function init(PluginManager $pluginManager, Cache $cache)
    {
        if ($cache->has("system.dcumentation.help.docs")) {
            $this->docs = $cache->getContexts("system.dcumentation.help.docs");
            return;
        }

        $plugins = $pluginManager->getPlugins();
        foreach ($plugins as $plugin => $info) {
            $path = $info['path'];

            $docs_dir = $path . DIRECTORY_SEPARATOR . 'docs';
            if (is_dir($docs_dir)) {
                $files = array_diff(scandir($docs_dir) ?? [], ['.', '..']);
                foreach ($files as $file) {
                    $full_path = $docs_dir . DIRECTORY_SEPARATOR . $file;
                    if (is_dir($full_path)) {
                        $this->loadDeepLinks($plugin, $full_path);
                    }
                    elseif (file_exists($full_path)) {
                        $filename = Str::create(pathinfo($full_path, PATHINFO_FILENAME));
                        $k = Str::create($plugin)->ucfirst()->value();
                        $this->docs[$k][] = [
                            'label' => $filename,
                            'path' => $full_path,
                        ];
                    }
                }
            }
        }

        if ($_ENV['APP_ENV'] === 'production') {
            $cache->set("system.dcumentation.help.docs", -1, ...$this->docs);
        }
    }

    private function loadDeepLinks(string $plugin, string $path)
    {
        $files = array_diff(scandir($path) ?? [], ['.', '..']);
        foreach ($files as $file) {
            $full_path = $path . DIRECTORY_SEPARATOR . $file;
            if (is_dir($full_path)) {
                $this->loadDeepLinks($plugin, $full_path);
            }
            if (file_exists($full_path)) {
                $filename = Str::create(pathinfo($full_path, PATHINFO_FILENAME));
                $k = Str::create($plugin)->ucfirst()->value();
                $this->deep_docs[$k][] = [
                    'label' => $filename,
                    'path' => $full_path,
                ];
            }
        }
    }

    public function getDocumentations()
    {
        return $this->docs;
    }

    public function getDeepDocumentations() {
        return $this->deep_docs;
    }

    public function getContent(string $group_id, string $docname)
    {
        foreach ($this->docs as $plugin => $docs) {
            foreach ($docs as $doc) {
                if (trim(strtolower($group_id)) === trim(strtolower($plugin))) {
                    if (trim(strtolower($doc['label'])) === trim(strtolower($docname))) {

                        if (empty($doc['path']) || !file_exists($doc['path'])) {
                            continue;
                        }

                        return file_get_contents($doc['path']);
                    }
                }
            }
        }

        return "";
    }

    public function getDeepDocContent(string $group_id, string $docname)
    {
        foreach ($this->deep_docs as $plugin => $docs) {
            foreach ($docs as $doc) {
                if (trim(strtolower($group_id)) === trim(strtolower($plugin))) {
                    if (trim(strtolower($doc['label'])) === trim(strtolower($docname))) {

                        if (empty($doc['path']) || !file_exists($doc['path'])) {
                            continue;
                        }

                        return file_get_contents($doc['path']);
                    }
                }
            }
        }

        return "";
    }
}
