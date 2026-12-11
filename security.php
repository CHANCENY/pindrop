<?php
    
/**
 * You can add your own global security check here.
 * Note: do not remove exist security declared unless you are okay in that security area.
 * You can learn how to implement security from <Simp\Pindrop\Security\MysqlSecurity\GlobalMysqlSanitizationSecurity>
 * 
 */
return [
    Simp\Pindrop\Security\RateLimit\GlobalRateLimitSecurity::class,
    Simp\Pindrop\Security\MysqlSecurity\GlobalMysqlSanitizationSecurity::class,
];