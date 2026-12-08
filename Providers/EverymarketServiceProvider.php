<?php

namespace Modules\Everymarket\Providers;

use Carbon\Carbon;
use App\Mailbox;
use Illuminate\Support\ServiceProvider;
use Illuminate\Database\Eloquent\Factory;

// Module alias.
define('EM_MODULE', 'everymarket');

class EverymarketServiceProvider extends ServiceProvider
{
    const MAX_ORDERS = 5;

    /**
     * Indicates if loading of the provider is deferred.
     *
     * @var bool
     */
    protected $defer = false;

    /**
     * Boot the application events.
     *
     * @return void
     */
    public function boot()
    {
        \Log::info('[Everymarket] EverymarketProvider boot() method called');
        $this->registerConfig();
        $this->registerViews();
        $this->registerFactories();
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');
        $this->hooks();
    }

    /**
     * Module hooks.
     */
    public function hooks()
    {
        \Log::info('[Everymarket] Service Provider hooks() method called');

        // Add module's CSS file to the application layout.
        \Eventy::addFilter('stylesheets', function($styles) {
            $styles[] = \Module::getPublicPath(EM_MODULE).'/css/module.css';
            return $styles;
        });

        // Add module's JS file to the application layout.
        \Eventy::addFilter('javascripts', function($javascripts) {
            $javascripts[] = \Module::getPublicPath(EM_MODULE).'/js/laroute.js';
            $javascripts[] = \Module::getPublicPath(EM_MODULE).'/js/module.js';
            return $javascripts;
        });

        // Add item to the mailbox menu.
        \Eventy::addAction('mailboxes.settings.menu', function($mailbox) {
            if (auth()->user()->isAdmin()) {
                echo \View::make('everymarket::partials/settings_menu', ['mailbox' => $mailbox])->render();
            }
        }, 34);

        // Section settings.
        \Eventy::addFilter('settings.sections', function($sections) {
            $sections[EM_MODULE] = ['title' => 'Everymarket', 'icon' => 'shopping-cart', 'order' => 550];

            return $sections;
        }, 35);

        // Section parameters.
        \Eventy::addFilter('settings.section_params', function($params, $section) {

            if ($section != EM_MODULE) {
                return $params;
            }

            $params['settings'] = [
                'everymarket.shop_domain' => [
                    'env' => 'EM_SHOP_DOMAIN',
                ],
                'everymarket.api_domain' => [
                    'env' => 'EM_API_DOMAIN',
                ],
                'everymarket.access_token' => [
                    'env' => 'EM_ACCESS_TOKEN',
                ],
                'everymarket.api_version' => [
                    'env' => 'EM_API_VERSION',
                ],
            ];

            // Validation.
            // $params['validator_rules'] = [
            //     'settings.everymarket\.shop_domain' => 'required',
            // ];

            return $params;
        }, 20, 2);

        // Settings view.
        \Eventy::addFilter('settings.view', function($view, $section) {
            if ($section != EM_MODULE) {
                return $view;
            } else {
                return 'everymarket::settings';
            }
        }, 20, 2);

        // Section settings.
        \Eventy::addFilter('settings.section_settings', function($settings, $section) {

            if ($section != EM_MODULE) {
                return $settings;
            }

            $settings['everymarket.shop_domain'] = config('everymarket.shop_domain');
            $settings['everymarket.api_domain'] = config('everymarket.api_domain');
            $settings['everymarket.access_token'] = config('everymarket.access_token');
            $settings['everymarket.api_version'] = config('everymarket.api_version');

            $mailboxes_enabled = \Auth::user()->mailboxesCanView(true);
            foreach ($mailboxes_enabled as $i => $mailbox) {
                if (!self::isMailboxApiEnabled($mailbox)) {
                    $mailboxes_enabled->forget($i);
                }
            }

            $settings['mailboxes_enabled'] = $mailboxes_enabled;

            return $settings;
        }, 20, 2);


        // Before saving settings.
        \Eventy::addFilter('settings.before_save', function($request, $section, $settings) {

            if ($section != EM_MODULE) {
                return $request;
            }

            if (!empty($request->settings['everymarket.api_domain'])) {
                $settings = $request->settings;

                $settings['everymarket.api_domain'] = preg_replace("/https?:\/\//i", '', $settings['everymarket.api_domain']);

                if (!\Helper::sanitizeRemoteUrl('https://'.$settings['everymarket.api_domain'])) {
                    $settings['everymarket.api_domain'] = '';
                }

                $request->merge([
                    'settings' => $settings,
                ]);
            }

            return $request;
        }, 20, 3);

        // After saving settings.
        \Eventy::addFilter('settings.after_save', function($response, $request, $section, $settings) {

            if ($section != EM_MODULE) {
                return $response;
            }

            if (self::isApiEnabled()) {
                // Check API credentials - create dummy customer object for testing
                $result = self::apiGetOrders('test@123.com');

                if (!empty($result['error'])) {
                    $request->session()->flash('flash_error', __('Error occurred connecting to the API').': '.$result['error']);
                } else {
                    $request->session()->flash('flash_success', __('Successfully connected to the API.'));
                }
            }

            return $response;
        }, 20, 4);

        // Show recent orders.
        \Eventy::addAction('conversation.after_prev_convs', function($customer, $conversation, $mailbox) {

            \Log::info('[Everymarket] Hook triggered - Customer: ' . ($customer ? $customer->id : 'null'));

            $load = false;
            $orders = [];

            if (!$customer) {
                \Log::info('[Everymarket] Hook: No customer object');
                return;
            }

            // Check all customer emails.
            $customer_emails = $customer->emails_cached->pluck('email');

            if (!count($customer_emails)) {
                \Log::info('[Everymarket] Hook: No customer emails found');
                return;
            }

            $global_enabled = \Everymarket::isApiEnabled();
            $mailbox_enabled = \Everymarket::isMailboxApiEnabled($mailbox);
            \Log::info('[Everymarket] Hook: Global enabled: ' . ($global_enabled ? 'yes' : 'no') . ', Mailbox enabled: ' . ($mailbox_enabled ? 'yes' : 'no'));

            if (!$global_enabled && !$mailbox_enabled) {
                \Log::info('[Everymarket] Hook: API not enabled, skipping widget');
                return;
            }

            // Initialize variables
            $orders = [];
            $load = true;
            $shop_url = '';
            $api_url = '';

            // Check cache for existing orders
            foreach ($customer_emails as $customer_email) {
                if (self::isMailboxApiEnabled($mailbox)) {
                    $settings = self::getMailboxEverymarketSettings($mailbox);
                    $shop_url = $settings['shop_domain'] ?? '';
                    $api_url = $settings['api_domain'] ?? '';
                    $cached_orders_json = \Cache::get('em_orders_'.$mailbox->id.'_'.$customer_email);
                } else {
                    $cached_orders_json = \Cache::get('em_orders_'.$customer_email);
                }

                if ($cached_orders_json && is_array($cached_orders_json)) {
                    $orders = $cached_orders_json;
                    $load = false;
                    break;
                }
            }

            // if (self::isApiEnabled()) {
            //     $result = self::apiGetOrders($customer_email);

            //     if (!empty($result['error'])) {
            //         \Log::error('[WooCommerce] '.$result['error']);
            //     } elseif (!empty($result['data'])) {
            //         $orders = $result['data'];

            //         // Cache orders for an hour.
            //         \Cache::put('wc_orders_'.$customer_email, $orders, now()->addMinutes(60));
            //     }
            // }

            // Single order in history + empty Order Number field → set it automatically
            if (!empty($orders) && (\Everymarket::isApiEnabled() || self::isMailboxApiEnabled($mailbox))) {
                self::syncSingleOrderNumberCustomField($conversation, $mailbox, $orders);
            }

            $load_order_details_on_load = false;
            if (\Everymarket::isApiEnabled() || self::isMailboxApiEnabled($mailbox)) {
                $custom_field = \DB::table('custom_fields')
                    ->where('mailbox_id', $mailbox->id)
                    ->where('name', 'Order Number')
                    ->first();
                if ($custom_field) {
                    $ccf = \DB::table('conversation_custom_field')
                        ->where('conversation_id', $conversation->id)
                        ->where('custom_field_id', $custom_field->id)
                        ->first();
                    if (!$ccf && \Illuminate\Support\Facades\Schema::hasTable('conversation_custom_fields')) {
                        $ccf = \DB::table('conversation_custom_fields')
                            ->where('conversation_id', $conversation->id)
                            ->where('custom_field_id', $custom_field->id)
                            ->first();
                    }
                    if ($ccf && !empty(trim($ccf->value ?? ''))) {
                        $load_order_details_on_load = true;
                    }
                }
            }

            echo \View::make('everymarket::partials/orders', [
                'orders'                    => $orders,
                'customer'                  => $customer,
                'customer_emails'           => $customer_emails,
                'load'                      => $load,
                'shop_url'                  => \Everymarket::getSanitizedShopDomain($shop_url),
                'api_url'                   => \Everymarket::getSanitizedApiDomain($api_url),
                'load_order_details_on_load'=> $load_order_details_on_load,
            ])->render();

        }, 12, 3);

        // Priority and Order Number columns in conversation list (after Assigned To)
        \Eventy::addFilter('conversations_table.preload_table_data', function($conversations) {
            return self::preloadConversationCustomFields($conversations);
        });

        \Eventy::addAction('conversations_table.col_before_conv_number', function() {
            echo '<col class="conv-priority">';
            echo '<col class="conv-order-number">';
        });

        \Eventy::addAction('conversations_table.th_before_conv_number', function() {
            $sorting = \App\Conversation::getConvTableSorting();
            echo '<th class="conv-priority">';
            echo '<span class="conv-col-sort" data-sort-by="priority" data-order="' . ($sorting['sort_by'] == 'priority' ? $sorting['order'] : 'asc') . '">';
            echo __('Priority');
            if ($sorting['sort_by'] == 'priority' && $sorting['order'] == 'desc') echo '↑';
            if ($sorting['sort_by'] == 'priority' && $sorting['order'] == 'asc') echo '↓';
            echo '</span>';
            echo '</th>';
            echo '<th class="conv-order-number">';
            echo '<span class="conv-col-sort" data-sort-by="order_number" data-order="' . ($sorting['sort_by'] == 'order_number' ? $sorting['order'] : 'asc') . '">';
            echo __('Order Number');
            if ($sorting['sort_by'] == 'order_number' && $sorting['order'] == 'desc') echo '↑';
            if ($sorting['sort_by'] == 'order_number' && $sorting['order'] == 'asc') echo '↓';
            echo '</span>';
            echo '</th>';
        });

        \Eventy::addAction('conversations_table.td_before_conv_number', function($conversation) {
            $values = self::getConversationCustomFieldValues($conversation);
            echo '<td class="conv-priority">' . e($values['priority']) . '</td>';
            echo '<td class="conv-order-number">' . e($values['order_number']) . '</td>';
        }, 20, 1);

        \Eventy::addFilter('conversations_table.col_counter', function($count) {
            return $count + 2;
        });

        // Allow sorting by Priority and Order Number
        \Eventy::addFilter('conversations.table_sorting', function($result) {
            $request = request();
            if (!empty($request->sorting['sort_by']) && !empty($request->sorting['order']) &&
                in_array($request->sorting['sort_by'], ['priority', 'order_number']) &&
                in_array($request->sorting['order'], ['asc', 'desc'])) {
                $result['sort_by'] = $request->sorting['sort_by'];
                $result['order'] = $request->sorting['order'];
            }
            return $result;
        });

        // Add join and orderBy for custom field sorting; skip invalid orderBy in default loop
        \Eventy::addFilter('folder.conversations_query', function($query, $folder, $user_id) {
            return self::applyCustomFieldSorting($query, $folder);
        }, 20, 3);

        \Eventy::addFilter('folder.conversations_order_by_array', function($order_bys, $folder) {
            $sorting = \App\Conversation::getConvTableSorting();
            if (in_array($sorting['sort_by'], ['priority', 'order_number'])) {
                return []; // Already applied in folder.conversations_query
            }
            return $order_bys;
        }, 20, 2);

        // Conversation list: highlight rows when any outgoing reply to the customer failed to send.
        \Eventy::addFilter('conversations_table.preload_table_data', function ($conversations) {
            return \Modules\Everymarket\Support\ConversationOutgoingFailedHelper::preloadFailedOutgoingConversationIds($conversations);
        }, 20, 1);

        \Eventy::addAction('conversations_table.row_class', function ($conversation) {
            if (\Modules\Everymarket\Support\ConversationOutgoingFailedHelper::conversationHasFailedOutgoing($conversation->id)) {
                echo 'em-conv-outgoing-failed';
            }
        }, 25, 1);

        // FreeScout's own outgoing emails may come back to the INBOX (Auto-BCC,
        // forwarding/routing rules) and get imported as duplicate threads,
        // because outgoing threads do not store their generated Message-ID in
        // threads.message_id. Skip fetched messages whose own Message-ID was
        // generated by this FreeScout instance for an existing thread.
        \Eventy::addFilter('fetch_emails.should_save_thread', function ($save, $data) {
            if ($save === false) {
                return $save;
            }
            try {
                $message_id = $data['message_id'] ?? '';

                // Replies and auto replies: FS_reply-{thread_id}-{hash}@...
                $prefixes = [
                    \MailHelper::MESSAGE_ID_PREFIX_REPLY_TO_CUSTOMER,
                    \MailHelper::MESSAGE_ID_PREFIX_AUTO_REPLY,
                ];
                foreach ($prefixes as $prefix) {
                    if (preg_match('/^'.preg_quote($prefix, '/').'\-(\d+)\-([a-z0-9]+)@/', $message_id, $m)
                        && $m[2] == \MailHelper::getMessageIdHash($m[1])
                        && \App\Thread::find($m[1])
                    ) {
                        \Log::info('[Everymarket] Skipping own outgoing message fetched back: '.$message_id);
                        return false;
                    }
                }

                // User notifications: FS_notify-{thread_id}-{user_id}-...
                if (preg_match('/^'.preg_quote(\MailHelper::MESSAGE_ID_PREFIX_NOTIFICATION, '/').'\-(\d+)\-(\d+)\-/', $message_id, $m)
                    && \App\Thread::find($m[1])
                ) {
                    \Log::info('[Everymarket] Skipping own notification fetched back: '.$message_id);
                    return false;
                }
            } catch (\Throwable $e) {
                // Keep default behavior.
            }
            return $save;
        }, 20, 2);

        // Yahoo iOS (and similar clients) put the customer's new text BEFORE
        // a nested <html> document containing the quoted original.
        // separateReply() keeps only <html>...</html> blocks, so the new text
        // gets lost and only the quoted history is saved as the thread body.
        // When real content precedes the first <html> tag, strip the nested
        // html/head/body tags so the whole message is processed as one document.
        \Eventy::addFilter('fetch_emails.separate_reply.preprocess_body', function ($body) {
            try {
                if (!is_string($body) || $body === '') {
                    return $body;
                }
                $pos = mb_stripos($body, '<html');
                if ($pos === false || $pos === 0) {
                    return $body;
                }
                $prefix_text = trim(\Helper::htmlToText(mb_substr($body, 0, $pos)));
                if ($prefix_text === '') {
                    return $body;
                }
                $body = preg_replace('/<head[^>]*>.*?<\/head>/is', '', $body);
                $body = preg_replace('/<\/?(html|body)[^>]*>/i', '', $body);
            } catch (\Throwable $e) {
                // On any failure keep the original body.
            }
            return $body;
        }, 20, 1);

        // Fast path for searching conversations by email or EM order number.
        \Eventy::addFilter('search.conversations.perform', function ($result, $q, $filters, $user) {
            if ($result !== '') {
                return $result;
            }
            try {
                return \Modules\Everymarket\Services\ConversationSearchOptimizer::perform($q, $filters, $user);
            } catch (\Throwable $e) {
                \Log::warning('[Everymarket] Search fast path failed: '.$e->getMessage());
                return $result;
            }
        }, 10, 4);
    }

    /**
     * Add join and orderBy for Priority/Order Number custom field sorting.
     */
    protected static function applyCustomFieldSorting($query, $folder)
    {
        try {
            if (!$folder || !$folder->mailbox_id) {
                return $query;
            }
            $sorting = \App\Conversation::getConvTableSorting();
            if (!in_array($sorting['sort_by'], ['priority', 'order_number'])) {
                return $query;
            }
            if (!\Illuminate\Support\Facades\Schema::hasTable('custom_fields')) {
                $query->orderBy('conversations.id', 'asc');
                return $query;
            }
            $ccfTable = \Illuminate\Support\Facades\Schema::hasTable('conversation_custom_field')
                ? 'conversation_custom_field'
                : (\Illuminate\Support\Facades\Schema::hasTable('conversation_custom_fields') ? 'conversation_custom_fields' : null);
            if (!$ccfTable || !$folder->mailbox_id) {
                $query->orderBy('conversations.id', 'asc');
                return $query;
            }
            $cf = \DB::table('custom_fields')
                ->where('mailbox_id', $folder->mailbox_id)
                ->where('name', $sorting['sort_by'] === 'priority' ? 'Priority' : 'Order Number')
                ->first();
            if (!$cf) {
                $query->orderBy('conversations.id', 'asc');
                return $query;
            }
            $alias = 'em_cf_' . $sorting['sort_by'];
            $query->leftJoin($ccfTable . ' as ' . $alias, function($join) use ($alias, $cf) {
                $join->on('conversations.id', '=', $alias . '.conversation_id')
                     ->where($alias . '.custom_field_id', '=', $cf->id);
            });
            $query->orderBy($alias . '.value', $sorting['order']);
            return $query;
        } catch (\Throwable $e) {
            \Log::warning('[Everymarket] applyCustomFieldSorting failed: ' . $e->getMessage());
            $query->orderBy('conversations.id', 'asc');
            return $query;
        }
    }

    /**
     * Preload Priority and Order Number custom field values for conversations table.
     */
    protected static function preloadConversationCustomFields($conversations)
    {
        if (!$conversations || $conversations->isEmpty()) {
            return $conversations;
        }
        if (!\Illuminate\Support\Facades\Schema::hasTable('custom_fields')) {
            return $conversations;
        }
        $ccfTable = \Illuminate\Support\Facades\Schema::hasTable('conversation_custom_field')
            ? 'conversation_custom_field'
            : (\Illuminate\Support\Facades\Schema::hasTable('conversation_custom_fields') ? 'conversation_custom_fields' : null);
        if (!$ccfTable) {
            return $conversations;
        }
        $convIds = $conversations->pluck('id')->toArray();
        $cache = array_fill_keys($convIds, ['priority' => '', 'order_number' => '']);
        $mailboxIds = $conversations->pluck('mailbox_id')->unique()->filter()->values();
        $customFields = \DB::table('custom_fields')
            ->whereIn('mailbox_id', $mailboxIds)
            ->whereIn('name', ['Priority', 'Order Number'])
            ->get()
            ->groupBy('mailbox_id');
        foreach ($mailboxIds as $mailboxId) {
            $cfs = $customFields->get($mailboxId, collect());
            $cfByName = $cfs->keyBy('name');
            $priorityCf = $cfByName->get('Priority');
            $orderNumberCf = $cfByName->get('Order Number');
            if (!$priorityCf && !$orderNumberCf) {
                continue;
            }
            $cfIds = array_filter([$priorityCf->id ?? null, $orderNumberCf->id ?? null]);
            if (empty($cfIds)) {
                continue;
            }
            $convIdsForMailbox = $conversations->where('mailbox_id', $mailboxId)->pluck('id')->toArray();
            if (empty($convIdsForMailbox)) {
                continue;
            }
            $rows = \DB::table($ccfTable)
                ->whereIn('conversation_id', $convIdsForMailbox)
                ->whereIn('custom_field_id', $cfIds)
                ->get();
            foreach ($rows as $row) {
                $convId = $row->conversation_id;
                if (!isset($cache[$convId])) {
                    $cache[$convId] = ['priority' => '', 'order_number' => ''];
                }
                $val = trim((string) ($row->value ?? ''));
                if ($priorityCf && $row->custom_field_id == $priorityCf->id) {
                    $cache[$convId]['priority'] = $val;
                }
                if ($orderNumberCf && $row->custom_field_id == $orderNumberCf->id) {
                    $cache[$convId]['order_number'] = $val;
                }
            }
        }
        self::$convCustomFieldsCache = $cache;
        return $conversations;
    }

    protected static $convCustomFieldsCache = [];

    /**
     * Get Priority and Order Number for a conversation (from preloaded cache or fallback).
     */
    protected static function getConversationCustomFieldValues($conversation)
    {
        $convId = $conversation->id;
        if (isset(self::$convCustomFieldsCache[$convId])) {
            return self::$convCustomFieldsCache[$convId];
        }
        $priority = '';
        $orderNumber = '';
        if (\Illuminate\Support\Facades\Schema::hasTable('custom_fields')) {
            $ccfTable = \Illuminate\Support\Facades\Schema::hasTable('conversation_custom_field')
                ? 'conversation_custom_field'
                : (\Illuminate\Support\Facades\Schema::hasTable('conversation_custom_fields') ? 'conversation_custom_fields' : null);
            if ($ccfTable && $conversation->mailbox_id) {
                foreach (['Priority', 'Order Number'] as $name) {
                    $cf = \DB::table('custom_fields')
                        ->where('mailbox_id', $conversation->mailbox_id)
                        ->where('name', $name)
                        ->first();
                    if ($cf) {
                        $ccf = \DB::table($ccfTable)
                            ->where('conversation_id', $convId)
                            ->where('custom_field_id', $cf->id)
                            ->first();
                        $val = $ccf ? trim($ccf->value ?? '') : '';
                        if ($name === 'Priority') {
                            $priority = $val;
                        } else {
                            $orderNumber = $val;
                        }
                    }
                }
            }
        }
        if ($priority === '' && $orderNumber === '') {
            $priority = $conversation->getMeta('custom_fields.priority', '');
            $orderNumber = $conversation->getMeta('custom_fields.order_number', '');
        }
        return ['priority' => $priority, 'order_number' => $orderNumber];
    }

    /**
     * If customer order history has exactly one distinct order number, set the
     * "Order Number" custom field on the conversation (and meta) so Order Details can load.
     * Does nothing if Order Number is already set (custom field or meta).
     */
    public static function syncSingleOrderNumberCustomField($conversation, $mailbox, array $orders)
    {
        if (!$conversation || !$mailbox || empty($orders)) {
            return false;
        }

        if (!\Illuminate\Support\Facades\Schema::hasTable('custom_fields')) {
            return false;
        }

        $unique = [];
        foreach ($orders as $order) {
            if (!is_array($order) || !isset($order['number'])) {
                continue;
            }
            $n = trim((string) $order['number']);
            if ($n !== '') {
                $unique[$n] = true;
            }
        }

        if (count($unique) !== 1) {
            return false;
        }

        $orderNumberKeys = array_keys($unique);
        $orderNumber = $orderNumberKeys[0];

        $customField = \DB::table('custom_fields')
            ->where('mailbox_id', $mailbox->id)
            ->where('name', 'Order Number')
            ->first();

        if (!$customField) {
            return false;
        }

        $ccfTable = \Illuminate\Support\Facades\Schema::hasTable('conversation_custom_field')
            ? 'conversation_custom_field'
            : (\Illuminate\Support\Facades\Schema::hasTable('conversation_custom_fields') ? 'conversation_custom_fields' : null);

        if (!$ccfTable) {
            return false;
        }

        $existing = \DB::table($ccfTable)
            ->where('conversation_id', $conversation->id)
            ->where('custom_field_id', $customField->id)
            ->first();

        $current = $existing ? trim((string) ($existing->value ?? '')) : '';
        if ($current === '') {
            $current = trim((string) $conversation->getMeta('custom_fields.order_number', ''));
        }

        if ($current !== '') {
            return $current === $orderNumber;
        }

        try {
            if ($existing) {
                \DB::table($ccfTable)
                    ->where('conversation_id', $conversation->id)
                    ->where('custom_field_id', $customField->id)
                    ->update(['value' => $orderNumber]);
            } else {
                \DB::table($ccfTable)->insert([
                    'conversation_id' => $conversation->id,
                    'custom_field_id' => $customField->id,
                    'value' => $orderNumber,
                ]);
            }
        } catch (\Throwable $e) {
            \Log::warning('[Everymarket] syncSingleOrderNumberCustomField failed: ' . $e->getMessage());
            return false;
        }

        \Eventy::filter('conversation.set_custom_field', false, $conversation, 'Order Number', $orderNumber);
        $conversation->setMeta('custom_fields.order_number', $orderNumber, true);

        if (isset(self::$convCustomFieldsCache[$conversation->id])) {
            self::$convCustomFieldsCache[$conversation->id]['order_number'] = $orderNumber;
        }

        return true;
    }

    public static function isApiEnabled()
    {
        return (config('everymarket.shop_domain') && config('everymarket.api_domain') && config('everymarket.access_token') && config('everymarket.api_version'));
    }

    public static function isMailboxApiEnabled($mailbox)
    {
        if (empty($mailbox) || empty($mailbox->everymarket)) {
            return false;
        }
        $settings = self::getMailboxEverymarketSettings($mailbox);

        return (!empty($settings['shop_domain']) && !empty($settings['api_domain']) && !empty($settings['access_token']) && !empty($settings['api_version']));
    }

    public static function getMailboxEverymarketSettings($mailbox)
    {
        return json_decode($mailbox->everymarket ?: '', true);
    }

    public static function formatDate($date)
    {
        $date_carbon = Carbon::parse($date);

        if (!$date_carbon) {
            return '';
        }

        return $date_carbon->format('M j, Y');
    }

    public static function getSanitizedShopDomain($shop_domain = '')
    {
        if (empty($shop_domain)) {
            $shop_domain = config('everymarket.shop_domain');
        }

        // Remove protocol if present
        $shop_domain = preg_replace("/https?:\/\//i", '', $shop_domain);

        // Remove trailing slash if present
        $shop_domain = rtrim($shop_domain, '/');

        return 'https://' . $shop_domain;
    }

    public static function getSanitizedApiDomain($api_domain = '')
    {
        if (empty($api_domain)) {
            $api_domain = config('everymarket.api_domain');
        }

        // Remove protocol if present
        $api_domain = preg_replace("/https?:\/\//i", '', $api_domain);

        // Remove trailing slash if present
        $api_domain = rtrim($api_domain, '/');

        return 'https://' . $api_domain;
    }

    public static function getApiInfo($mailbox)
    {
        // Get credentials (global or per-mailbox)
        if ($mailbox && \Everymarket::isMailboxApiEnabled($mailbox)) {
            $settings = self::getMailboxEverymarketSettings($mailbox);
            $api_domain = $settings['api_domain'];
            $access_token = $settings['access_token'];
            $api_version = $settings['api_version'];
            \Log::info('[Everymarket] Using mailbox settings - Domain: ' . $api_domain . ', Version: ' . $api_version . ', Token: ' . substr($access_token, 0, 10) . '...');
        } else {
            $api_domain = config('everymarket.api_domain');
            $access_token = config('everymarket.access_token');
            $api_version = config('everymarket.api_version');
            \Log::info('[Everymarket] Using global settings - Domain: ' . $api_domain . ', Version: ' . $api_version . ', Token: ' . substr($access_token, 0, 10) . '...');
        }

        $api_url = self::getSanitizedApiDomain($api_domain);
        \Log::info('[Everymarket] API URL: ' . $api_url);

        return ['api_url' => $api_url, 'access_token' => $access_token, 'api_version' => $api_version];
    }

    /**
     * Retrieve Everymarket orders for customer.
     * Uses customer ID caching to optimize API calls.
     */
    public static function apiGetOrders($customer_email, $mailbox = null)
    {
        $response = [
            'error' => '',
            'data' => [],
        ];

        // Get credentials (global or per-mailbox)
        $api_info = self::getApiInfo($mailbox);

        // Fetch orders by customer email (using customer-specific orders endpoint)
        $orders_url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders?q[email_eq]=' . urlencode($customer_email) . '&q[state_eq]=complete&token=' . $api_info["access_token"];

        $orders_result = self::makeEverymarketApiCall($orders_url);

        if (!empty($orders_result['error'])) {
            return ['error' => $orders_result['error'], 'data' => []];
        }

        $orders = [];
        foreach($orders_result['data']['orders'] as $key => $order) {
            $cs_requests_url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders/' . $order['number'] . '/cs_requests?token=' . $api_info["access_token"];
            $cs_requests_result = self::makeEverymarketApiCall($cs_requests_url);
            if(empty($cs_requests_result['error'])) {
                $order['cs_requests'] = $cs_requests_result['data'];
            }

            $onway_result = self::apiGetOrderOnway($order['number'], $mailbox);
            $order['onway_items'] = !empty($onway_result['data']) ? $onway_result['data'] : [];

            $shipments_result = self::apiGetOrderShipmentsDetail($order['number'], $mailbox);
            $order['order_item_shipments'] = !empty($shipments_result['data']) ? $shipments_result['data'] : [];

            $orders[$key] = $order;
        }

        return ['error' => '', 'data' => $orders ?? []];
    }

    /**
     * Retrieve a single order by order number from Everymarket API.
     */
    public static function apiGetOrderByNumber($order_number, $mailbox = null)
    {
        $response = ['error' => '', 'data' => null];

        if (empty($order_number)) {
            return $response;
        }

        $api_info = self::getApiInfo($mailbox);
        $orders_url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders?q[number_eq]=' . urlencode($order_number) . '&q[state_eq]=complete&token=' . $api_info["access_token"];

        $orders_result = self::makeEverymarketApiCall($orders_url);

        if (!empty($orders_result['error'])) {
            return ['error' => $orders_result['error'], 'data' => null];
        }

        $orders = $orders_result['data']['orders'] ?? [];
        if (empty($orders)) {
            // Fallback: try number_start in case number_eq is not supported
            $orders_url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders?q[number_start]=' . urlencode($order_number) . '&q[state_eq]=complete&token=' . $api_info["access_token"];
            $orders_result = self::makeEverymarketApiCall($orders_url);
            $orders = $orders_result['data']['orders'] ?? [];
        }

        $order = null;
        foreach ($orders as $o) {
            if (isset($o['number']) && (string)$o['number'] === (string)$order_number) {
                $order = $o;
                break;
            }
        }
        if (!$order && !empty($orders)) {
            $order = $orders[0];
        }

        if ($order) {
            $cs_requests_url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders/' . $order['number'] . '/cs_requests?token=' . $api_info["access_token"];
            $cs_requests_result = self::makeEverymarketApiCall($cs_requests_url);
            if (empty($cs_requests_result['error'])) {
                $order['cs_requests'] = $cs_requests_result['data'] ?? [];
            } else {
                $order['cs_requests'] = [];
            }

            // Fetch onway inventory + ASN tracking data
            $onway_result = self::apiGetOrderOnway($order['number'], $mailbox);
            $order['onway_items'] = !empty($onway_result['data']) ? $onway_result['data'] : [];

            // Fetch per-order-item shipment details (eccang, shipstation, fulfill orders)
            $shipments_result = self::apiGetOrderShipmentsDetail($order['number'], $mailbox);
            $order['order_item_shipments'] = !empty($shipments_result['data']) ? $shipments_result['data'] : [];
        }

        return ['error' => '', 'data' => $order];
    }

    /**
     * Retrieve onway inventory and ASN tracking for an order's line items.
     */
    public static function apiGetOrderOnway($order_number, $mailbox = null)
    {
        $response = ['error' => '', 'data' => []];

        if (empty($order_number)) {
            return $response;
        }

        $api_info = self::getApiInfo($mailbox);
        $url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders/' . urlencode($order_number) . '/onway?token=' . $api_info["access_token"];

        $result = self::makeEverymarketApiCall($url, null, null, self::bearerAuthHeader());

        if (!empty($result['error'])) {
            \Log::warning('[Everymarket] apiGetOrderOnway error: ' . $result['error']);
            return ['error' => $result['error'], 'data' => []];
        }

        return ['error' => '', 'data' => $result['data'] ?? []];
    }

    /**
     * Retrieve shipment details (eccang, shipstation, fulfill orders) for an order's items.
     */
    public static function apiGetOrderShipmentsDetail($order_number, $mailbox = null)
    {
        $response = ['error' => '', 'data' => []];

        if (empty($order_number)) {
            return $response;
        }

        $api_info = self::getApiInfo($mailbox);
        $url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders/' . urlencode($order_number) . '/shipments_detail?token=' . $api_info["access_token"];

        $result = self::makeEverymarketApiCall($url, null, null, self::bearerAuthHeader());

        if (!empty($result['error'])) {
            \Log::warning('[Everymarket] apiGetOrderShipmentsDetail error: ' . $result['error']);
            return ['error' => $result['error'], 'data' => []];
        }

        return ['error' => '', 'data' => $result['data'] ?? []];
    }

    public static function apiGetCustomers($search_input, $mailbox = null)
    {
        $response = [
            'error' => '',
            'data' => [],
        ];

        $api_info = self::getApiInfo($mailbox);

        $customers_url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders?q[state_eq]=complete&token=' . $api_info["access_token"];

        if(substr($search_input, 0, 2) == "EM" || substr($search_input, 0, 3) == "#EM") {
            if(substr($search_input, 0, 1) == "#") {
                $search_input = substr($search_input, 1);
            }
            $customers_url .= '&q[number_start]=' . $search_input;
        } elseif( strpos($search_input, "@") !== false) {
            $customers_url .= '&q[email_i_cont]=' . urlencode($search_input);
        } else {
            return ['error' => 'Please search by customer order or email', 'data' => []];
        }
        
        $customers_result = self::makeEverymarketApiCall($customers_url);

        if (!empty($customers_result['error'])) {
            return ['error' => $customers_result['error'], 'data' => []];
        }

        return ['error' => '', 'data' => $customers_result['data']['orders'] ?? []];
    }

    public static function apiPostCsRequests($request, $mailbox = null)
    {
        $api_info = self::getApiInfo($mailbox);
        $order_number = $request->order_number ?? '';
        
        if (empty($order_number)) {
            return ['error' => 'Order number is required', 'data' => []];
        }

        $url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders/' . $order_number . '/cs_requests?token=' . $api_info["access_token"];

        $post_data = [
            'line_item_id' => $request->line_item_id ?? null,
            'reason' => $request->reason ?? null,
            'note' => $request->note ?? null,
            'user_email' => $request->user_email ?? null,
            'resolution_type' => $request->resolution_type ?? null,
        ];

        return self::makeEverymarketApiCall($url, $post_data);
    }

    /**
     * Post an event/note to an existing CS request.
     * 
     * @param string $order_number
     * @param string $order_request_id The CS request ID
     * @param string $line_item_id
     * @param string $note
     * @param string|null $user_email
     * @param Mailbox|null $mailbox
     * @param string|null $resolution_type return_and_refund or refund_only when reason is return
     * @return array
     */
    public static function apiPostCsRequestEvent($order_number, $order_request_id, $note, $user_email = null, $mailbox = null, $resolution_type = null)
    {
        $api_info = self::getApiInfo($mailbox);
        
        if (empty($order_request_id) || empty($note)) {
            return ['error' => 'Order request ID and note are required', 'data' => []];
        }

        $url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders/' . $order_number . '/cs_requests/' . $order_request_id . '/events?token=' . $api_info["access_token"];

        $post_data = [
            'note' => $note,
            'user_email' => $user_email,
        ];

        if ($resolution_type !== null && $resolution_type !== '') {
            $post_data['resolution_type'] = $resolution_type;
        }

        return self::makeEverymarketApiCall($url, $post_data);
    }

    /**
     * Finalize/close a CS request.
     * 
     * @param string $order_number
     * @param string $order_request_id The CS request ID
     * @param string|null $note Optional note
     * @param string|null $user_email
     * @param Mailbox|null $mailbox
     * @return array
     */
    public static function apiFinalizeCsRequest($order_number, $order_request_id, $note = null, $user_email = null, $mailbox = null)
    {
        $api_info = self::getApiInfo($mailbox);
        
        if (empty($order_number) || empty($order_request_id)) {
            return ['error' => 'Order number and order request ID are required', 'data' => []];
        }

        $url = $api_info["api_url"] . '/api/' . $api_info["api_version"] . '/orders/' . $order_number . '/cs_requests/' . $order_request_id . '/finalize?token=' . $api_info["access_token"];

        $post_data = [];
        if ($note !== null) {
            $post_data['note'] = $note;
        }
        if ($user_email !== null) {
            $post_data['user_email'] = $user_email;
        }

        return self::makeEverymarketApiCall($url, $post_data);
    }

    /**
     * Reopen a finalized CS request (no note; event note is stored empty).
     *
     * @param string $order_number
     * @param string $order_request_id
     * @param string|null $user_email
     * @param Mailbox|null $mailbox
     * @return array
     */
    public static function apiReopenCsRequest($order_number, $order_request_id, $user_email = null, $mailbox = null)
    {
        $api_info = self::getApiInfo($mailbox);

        if (empty($order_number) || empty($order_request_id)) {
            return ['error' => 'Order number and order request ID are required', 'data' => []];
        }

        $url = $api_info['api_url'].'/api/'.$api_info['api_version'].'/orders/'.$order_number.'/cs_requests/'.$order_request_id.'/reopen?token='.$api_info['access_token'];

        $post_data = [
            'note' => '',
        ];
        if ($user_email !== null) {
            $post_data['user_email'] = $user_email;
        }

        return self::makeEverymarketApiCall($url, $post_data);
    }

    /**
     * Delete the latest note event on a CS request (Everymarket API must enforce author = user_email).
     *
     * @param string $order_number
     * @param string $order_request_id
     * @param string|int $event_id
     * @param string|null $user_email Authenticated agent email (API checks ownership)
     * @param Mailbox|null $mailbox
     * @return array
     */
    public static function apiDeleteCsRequestEvent($order_number, $order_request_id, $event_id, $user_email = null, $mailbox = null)
    {
        $api_info = self::getApiInfo($mailbox);

        if (empty($order_number) || empty($order_request_id) || $event_id === '' || $event_id === null) {
            return ['error' => 'Order number, request ID, and event ID are required', 'data' => []];
        }

        $url = $api_info['api_url'].'/api/'.$api_info['api_version'].'/orders/'.$order_number.'/cs_requests/'.$order_request_id.'/events/'.$event_id.'?token='.$api_info['access_token'];

        $post_data = [];
        if ($user_email !== null && $user_email !== '') {
            $post_data['user_email'] = $user_email;
        }

        return self::makeEverymarketApiCall($url, $post_data, 'DELETE');
    }

    /**
     * Make Everymarket API call with authentication.
     *
     * @param string $url The API URL
     * @param array|null $post_data Optional JSON body (POST or DELETE)
     * @param string|null $http_method 'GET' (default when no body), 'POST', or 'DELETE'
     * @return array Response array with 'error' and 'data' keys
     */
    /**
     * Build the Authorization: Bearer header from the project ENV (EM_BEARER_TOKEN).
     * Returns an empty array when no token is configured.
     */
    private static function bearerAuthHeader()
    {
        $token = (string) config('everymarket.bearer_token', '');

        if ($token === '') {
            return [];
        }

        return ['Authorization: Bearer ' . $token];
    }

    private static function makeEverymarketApiCall($url, $post_data = null, $http_method = null, $extra_headers = [])
    {
        $response = ['error' => '', 'data' => []];

        try {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            \Helper::setCurlDefaultOptions($ch);
            curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge([
                'Content-Type: application/json'
            ], $extra_headers));
            curl_setopt($ch, CURLOPT_USERAGENT, config('app.curl_user_agent') ?: 'FreeScout-Everymarket-Integration');
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

            $method = 'GET';
            if ($http_method === 'DELETE') {
                $method = 'DELETE';
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
                if ($post_data !== null && $post_data !== []) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post_data));
                }
            } elseif ($post_data !== null) {
                $method = 'POST';
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post_data));
            }

            $json = curl_exec($ch);
            $status_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $json_decoded = json_decode($json, true);

            \Log::info('[Everymarket] API '.$method.' - Status: '.$status_code.', URL: '.$url);
            if ($post_data !== null && $post_data !== []) {
                \Log::info('[Everymarket] API '.$method.' Data: '.json_encode($post_data));
            }
            \Log::info('[Everymarket] API Response Body: ' . substr($json, 0, 500));

            if ($status_code >= 200 && $status_code < 300) {
                $response['data'] = $json_decoded;
            } else {
                $response['error'] = 'HTTP Status Code: ' . $status_code . ' (' . self::errorCodeDescr($status_code) . ')';

                if (!empty($json_decoded['errors'])) {
                    $response['error'] .= ' | API Error: ' . json_encode($json_decoded['errors']);
                }
            }

        } catch (\Exception $e) {
            $response['error'] = $e->getMessage();
        }

        if ($response['error']) {
            $response['error'] .= ' | Requested resource: ' . $url;
        }

        return $response;
    }

    public static function errorCodeDescr($code)
    {
        switch ($code) {
            case 400:
                $descr = __('Bad request');
                break;
            case 401:
            case 403:
                $descr = __('Authentication error. Check your Admin API access token and ensure it has the correct permissions.');
                break;
            case 0:
            case 404:
                $descr = __('Shop not found. Verify your shop domain is correct (e.g., mystore.everymarket.com)');
                break;
            case 429:
                $descr = __('Everymarket API rate limit exceeded. Please try again in a moment.');
                break;
            case 500:
                $descr = __('Internal shop error');
                break;
            default:
                $descr = __('Unknown error');
                break;
        }

        return $descr;
    }


    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
        $this->registerTranslations();

        $this->commands([
            \Modules\Everymarket\Console\AuditFetchedEmails::class,
            \Modules\Everymarket\Console\RepairThreadBodies::class,
            \Modules\Everymarket\Console\ActivateRepairedConversations::class,
            \Modules\Everymarket\Console\FetchGmailConversation::class,
            \Modules\Everymarket\Console\CleanupDuplicateThreads::class,
            \Modules\Everymarket\Console\PendEmOpsReplies::class,
        ]);
    }

    /**
     * Register config.
     *
     * @return void
     */
    protected function registerConfig()
    {
        $this->publishes([
            __DIR__.'/../Config/config.php' => config_path('everymarket.php'),
        ], 'config');
        $this->mergeConfigFrom(
            __DIR__.'/../Config/config.php', 'everymarket'
        );
    }

    /**
     * Register views.
     *
     * @return void
     */
    public function registerViews()
    {
        $viewPath = resource_path('views/modules/everymarket');

        $sourcePath = __DIR__.'/../Resources/views';

        $this->publishes([
            $sourcePath => $viewPath
        ],'views');

        $this->loadViewsFrom(array_merge(array_map(function ($path) {
            return $path . '/modules/everymarket';
        }, \Config::get('view.paths')), [$sourcePath]), 'everymarket');
    }

    /**
     * Register translations.
     *
     * @return void
     */
    public function registerTranslations()
    {
        $this->loadJsonTranslationsFrom(__DIR__ .'/../Resources/lang');
    }

    /**
     * Register an additional directory of factories.
     * @source https://github.com/sebastiaanluca/laravel-resource-flow/blob/develop/src/Modules/ModuleServiceProvider.php#L66
     */
    public function registerFactories()
    {
        if (! app()->environment('production')) {
            app(Factory::class)->load(__DIR__ . '/../Database/factories');
        }
    }

    /**
     * Get the services provided by the provider.
     *
     * @return array
     */
    public function provides()
    {
        return [];
    }
}
