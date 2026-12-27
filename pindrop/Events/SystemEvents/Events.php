<?php

namespace Simp\Pindrop\Events\SystemEvents;

class Events
{
    public const string USER_CREATING = 'user.creating';
    public const string USER_CREATED  = 'user.created';

    public const string USER_UPDATING = 'user.updating';
    public const string USER_UPDATED  = 'user.updated';

    public const string USER_DELETING = 'user.deleting';
    public const string USER_DELETED  = 'user.deleted';

    public const string AUTH_LOGIN        = 'auth.login';
    public const string AUTH_LOGOUT       = 'auth.logout';
    public const string AUTH_LOGIN_FAILED = 'auth.login_failed';

    public const string AUTH_PASSWORD_RESET = 'auth.password_reset';

    public const string REQUEST_RECEIVED = 'request.received';
    public const string REQUEST_HANDLED  = 'request.handled';

    public const string RESPONSE_BEFORE_SEND = 'response.before_send';
    public const string RESPONSE_SENT        = 'response.sent';

    public const string MENUS_LOADED = 'menus.loaded';

    public const string MENUS_ITEMS_RENDERER_READY = 'menus.item_renderer_renderer_ready';

    public const string PLUGIN_INSTALLED = "plugin.installed";
    public const string PLUGIN_UNINSTALLED = "plugin.uninstalled";
    public const string PLUGIN_ENABLED = "plugin.enabled";
    public const string PLUGIN_DISABLED = "plugin.disabled";

    public const string TWO_FACTOR_AUTHENTICATION_REQUIRED = "2fa.required";

    public const string HOME_PAGE_REQUEST = "pages.request.home";

    public const string FILE_CREATED = "file.created";

    public const string FILE_DELETED = "file.deleted";

    public const string FILE_COPY    = "file.copy";

    public const string FILE_MOVED   = "file.moved";

    public const string FILE_PUBLIC_URI = "file.public.uri";

    public const string STREAM_WRAPPER = "stream.wrapper";

}