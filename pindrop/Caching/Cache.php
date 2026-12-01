<?php

namespace Simp\Pindrop\Caching;

use ReflectionClass;
use Simp\Pindrop\Database\Database;
use Simp\Pindrop\Database\DatabaseService;

class Cache
{
    public function __construct(protected readonly DatabaseService $databaseService)
    {
        
    }

    /**
     * Add cache context
     * @param string $tag identifier of context
     * @param int $maxAge number of days how long cache should be valid
     * @param array $data data to be cached.
     * @throws NotCacheableException
     * @return int row id in table {system_caching_contexts}
     */
    public function set(string $tag,int $maxAge = -1, ...$data) {

        $processed = [];
        
        foreach($data as $key=>$value) {

            if (\is_scalar($value)) {
                $processed[$key] = [
                    'type' => 'scalar',
                    'data' => $value,
                ];
            }
            elseif (\is_array($value)) {
                $processed[$key] = [
                    'type' => 'array',
                    'data' => $value,
                ];
            }
            elseif(\is_object($value)) {

                $reflaction = new ReflectionClass($value);
                if (!$this->canObjectSerialized($reflaction)) {
                    throw new NotCacheableException("Object value of {$key} can not be cached due to property with value that cannot be serialized
                     Please check if you have value of [".DatabaseService::class."] or [".Database::class."]");
                }

                $processed[$key] = [
                    'type' => 'object',
                    'data' => \serialize($value),
                ];
            }
        }

        $savable = [
            'tag_name' => $this->createCacheableTag($tag),
            'max_age'  => $maxAge === -1 ? $maxAge : time() * $maxAge,
            'data' => \base64_encode(\json_encode($processed)),
        ];


        return $this->databaseService->table("system_caching_contexts")
        ->insert($savable);
    }

    private function canObjectSerialized(ReflectionClass $reflectionClass) {
        // remove all object that have databaseService or database
        $properties = $reflectionClass->getProperties();
        foreach ($properties as $key=>$property) {
            if ($property->getType() === DatabaseService::class || $property->getType() === Database::class) {
                return false;
            }
            if (\is_object($property) && ($property instanceof DatabaseService || $property instanceof Database)){
                return false;
            }
            elseif(\is_object($property->getValue($reflectionClass->newInstance()))) {
                $result = $this->canObjectSerialized(new ReflectionClass($property));
                if ($result === false) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Returns the data was cached.
     * @param array|string $tags
     * @return mixed
     */
    public function getContexts(array|string $tags) {
    
        if (is_string($tags)) {
            return $this->get($tags);
        }

        $list = [];
        foreach($tags as $name) {
            $list[$name] = $this->get($name);
        }
        return $list;
    }

    private function get(string $tag_name) {
        $row = $this->databaseService->table('system_caching_contexts')
        ->where('tag_name', '=', $this->createCacheableTag($tag_name))
        ->orderBy('created_at', 'DESC')
        ->limit(1)
        ->first();

        if (empty($row)) return null;

        if ($row['max_age'] < time() && $row['max_age'] !== -1) return null;

        $reversed = [];

        $data = json_decode(base64_decode($row['data']),true);
        
        foreach($data as $key=>$value) {
            if ($value['type'] === 'scalar' || $value['type'] === 'array') {
                $reversed[$key] = $value['data'];
                continue;
            }
            
            $reversed[$key] = \unserialize($value['data']);
        }


        return $reversed;

    }

    /**
     * Check if tag still has valid data.
     * @param string $tag_name
     * @return bool
     */
    public function isValid(string $tag_name) {
        return $this->databaseService->table("system_caching_contexts")
        ->where("max_age" ,'<', time())
        ->orWhere('max_age', '=', -1)
        ->where('tag_name', '=', $this->createCacheableTag($tag_name))
        ->exists();
    }

    public function createCacheableTag(string $tag_name) {
        // Trim and lowercase
        $tag_name = strtolower(trim($tag_name));

        // Remove everything except letters and spaces
        $tag_name = preg_replace('/[^a-z\s]u+/', '', $tag_name);

        // Replace spaces with underscore
        $tag_name = preg_replace('/\s+/', '_', $tag_name);

        // Replace multiple underscores with single
        $tag_name = preg_replace('/_+/', '_', $tag_name);

        // Trim underscores from start/end
        return trim(trim($tag_name, '_'),"'");
    }

    /**
     * Delete contexts by tag/tags
     * @param array|string $tags
     * @return int
     */
    public function delete(array|string $tags) {
        $queryBuilder = $this->databaseService->table('system_caching_contexts');

        $tags = is_string($tags) ?  [$this->createCacheableTag($tags)] : array_map([$this,'createCacheableTag'],$tags);

        $queryBuilder->whereIn('tag_name', $tags);

        return $queryBuilder->delete();
    }

    /**
     * Clear all cache contexts.
     * @return mixed
     */
    public function clear() {
        return $this->databaseService->table('system_caching_contexts')
        ->delete();
    }

    public function has(string $tag_name) {
        return $this->databaseService->table("system_caching_contexts")
        ->where("tag_name", "=", $this->createCacheableTag($tag_name))
        ->exists() && $this->isValid($tag_name);
    }

}