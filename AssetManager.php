<?php /** @noinspection PhpVariableNamingConventionInspection */

declare(strict_types=0);
/**
 * Created by:
 * User: kbruce
 * Date: 6/8/21
 * Time: 2:41 PM
 */

namespace estuaries_modules\AssetManager;


use chillerlan\QRCode\QRCode;
use Dompdf\Dompdf;
use estuaries\Authentication;
use estuaries\Core;
use estuaries\DB;
use estuaries\Forms;
use estuaries\Mailer;
use estuaries\Modules;
use estuaries\ListView;
use estuaries\SafeHtml;
use estuaries\Search;
use estuaries_modules\AssetManager\Reports\Checkouts as CheckoutReport;
use estuaries_modules\AssetManager\Reports\Compliance;
use estuaries_modules\AssetManager\Reports\Inventory;
use estuaries_modules\AssetManager\Reports\Mileage;
use estuaries_modules\AssetManager\Reports\Period;
use estuaries\ModulesInterface;
use estuaries\SimpleCRUD;
use estuaries\Templater;
use estuaries\User;
use estuaries\UsersExternal;
use estuaries\Utilities;
use FontLib\Table\Type\head;
use Ramsey\Uuid\Uuid;

/**
 * Class AssetManager
 * Asset management system for tracking and managing organizational assets
 *
 * Provides functionality for:
 * - Asset creation, editing and deletion
 * - Asset type management and configuration
 * - Asset checkout/checkin tracking
 * - Asset logging and reporting
 * - Integration with physical lockers
 * - QR code generation for assets
 *
 * @package estuaries_modules
 */
class AssetManager extends Modules implements ModulesInterface
{
    /** @var DB Database connection object */
    public DB $db;

    /** @var string Domain name of the site */
    public $site_domain;

    /** @var bool Whether current user has admin privileges */
    public bool $is_admin = false;

    /** Set by set_roles(); declared so reading it before then is false, not an error. */
    public bool $is_types_manager = false;

    /*
     * The methods a request may name (AssetManager 1.10.5); PostRouter
     * refuses anything else before the constructor runs. Read from what the
     * pages post — javascript.js, the templates' data-usemethod and hidden
     * usemethod fields, the forms built here (report, log, nav search), the
     * asset type edit form (process, action=edit), and the dashboard widget —
     * and pinned by tests/Unit/AssetManager/RequestSurfaceTest.php.
     *
     * Before this every public method was a handler, and the constructor's
     * authenticator_roles_redirect() only sets a 401 header on an ajax post and
     * lets the method run: anyone, signed in or not, could delete any asset
     * type's field definitions, rewrite its forms, create or overwrite assets,
     * save the asset type edit form, and search every asset. Each handler
     * listed here checks who is asking.
     *
     * A copied template's approve/deny buttons post to Bluesheets, and locker
     * administration posts to CheckoutLockers; neither is declared here.
     */
    public const REQUEST_METHODS = [
        'process',
        'widget',
        //using the module: an [Asset Manager] User (or above) or a site admin
        'ajax_search_assets',
        'ajax_nav_search',
        'ajax_widget_search',
        'get_my_checkout_list_ajax',
        'ajax_bluesheet_id_selected',
        'save_checkin_out',
        'save_log',
        //reports: a Reports Manager or admin
        'gen_report',
        //an asset type's assets, fields and forms: whoever administers that type
        'save_asset',
        'ajax_field_form',
        'ajax_field_form_selected',
        'ajax_field_form_save',
        'ajax_field_deep_delete',
        'ajax_field_groups_form',
        'ajax_form_builder_add_field',
        //1.10.6: the form builder's field picker and its "add the field I just
        //created" refresh. javascript.js posts both through ajaxPost(class,
        //method, ...), which the 1.10.5 scan did not read
        'ajax_get_form_group_selectbox',
        'ajax_form_builder_add_newly_created_field',
        'ajax_form_builder_save',
        //the Active/Inactive toggle on an asset (declared "function  ajax_set_is_active",
        //two spaces, which is how a search for it came up empty)
        'ajax_set_is_active',
        //1.11.0: the list's live search/sort/pager, and the setup screen's
        //in-place field moves, removals, additions and key-detail pins
        'ajax_asset_list',
        'ajax_section_field_move',
        'ajax_section_field_remove',
        'ajax_section_field_add',
        'ajax_field_key_detail',
        //1.13.2: one log's live search, sort and pager (an Asset Manager user)
        'ajax_log_table',
    ];

    /** Signed in, with a user behind the session. */
    private function signed_in(): bool
    {
        return !empty($this->session['user']['user_id'])
            && Authentication::is_allowed($this->session['user_roles'] ?? [], [3]);
    }

    /** Uses the module: [Asset Manager] User or above, or a site admin. */
    private function may_use(): bool
    {
        return $this->signed_in() && (($this->is_user ?? false) || $this->is_admin);
    }

    /**
     * Administers this asset type: an admin, a Type Manager, or the type's own
     * named manager — can_administer_type(), which the type's edit screen
     * already used. Signed in first, always.
     */
    private function may_administer_type($asset_types_id): bool
    {
        return $this->signed_in() && $this->can_administer_type($asset_types_id ?: null);
    }

    /** The type an asset field belongs to, for a request that names only the field. */
    private function field_type_id($asset_field_id): ?int
    {
        $row = $this->db->select('SELECT asset_types_id FROM asset_field WHERE asset_field_id = :id', ['id' => (int) $asset_field_id], 1);

        return isset($row['asset_types_id']) ? (int) $row['asset_types_id'] : null;
    }

    /**
     * Text for a flash message. set_message_*() print RAW HTML, and a title,
     * a name or a location is whatever somebody typed into a form (1.11.6).
     */
    private static function esc(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES);
    }

    /**
     * The asset_types columns the type form (form_prep()) posts, and the only
     * ones edit() writes. Every other key of table[asset_types] used to become
     * a column of the UPDATE, so a type's manager could post `deleted`, or a
     * date, or anything else the table holds (1.11.6).
     */
    private const TYPE_FORM_COLUMNS = [
        'title', 'description', 'fa_icon', 'user_id', 'restricted_to_roles', 'can_checkout',
        'alt_checkout_form', 'asset_locations', 'checkout_roles', 'locker_integration',
    ];

    /**
     * The asset_log columns a posted field may write its answer to: what
     * get_logger_storage_field_based_on_field_type() chooses, and the
     * date_logged a pre-1.9 form can still post (log_value_for_column() keeps
     * it honest). The inner key of a posted field is the column name, so
     * anything else — user_id, assets_id, deleted — is refused (1.11.6).
     */
    private const LOG_VALUE_COLUMNS = ['text', 'long_text', 'boolean', 'date_value', 'date_logged'];

    /** Say no: a message for the next page, and the text for an ajax caller. */
    private function refuse(string $what): string
    {
        $this->core->set_message_error("You do not have permission to {$what}.");

        return "<div class='alert alert-danger'>You do not have permission to " . htmlspecialchars($what, ENT_QUOTES) . ".</div>";
    }

    /** @var User User object for current user */
    public User $userObj;

    /** @var array URL segments after module base */
    public array $url_array;

    /** @var int Role ID for admin access */
    protected $role_admin = 2;

    /** @var string HTML for navigation links */
    protected string $nav_links_html;

    /** @var mixed Variables passed to module pages */
    protected $module_page_vars;

    /** @var array User roles and permissions */
    protected mixed $roles = [];

    /** @var bool Whether user has reporter privileges */
    protected bool $is_reporter;

    /** @var bool Whether user has viewing privileges */
    protected bool $is_user;

    /** @var bool Whether physical lockers are in use: CheckoutLockers is present and on (1.13.6). */
    protected bool $locker_integration = false;

    /** @var object|null CheckoutLockers, built only when it is present and on */
    protected ?object $locker = null;

    /** @var array Current asset type data */
    protected array $asset_type_array;

    /** @var array Current asset data */
    protected array $asset_array;
    use Forms;

    /**
     * Module constructor.
     * @param Core $core
     * @param array $get
     * @param array $post
     * @param array $session
     * @param string $module_name
     * @param null $attachment_id
     */
    public function __construct(Core $core, $get = [], $post = [], &$session = [], $module_name = __CLASS__, $attachment_id = null, $alternate_url_up_to_module = null, $module_page_vars = [])
    {
        parent::__construct($core, $get, $post, $session, $module_name, $attachment_id, $alternate_url_up_to_module, $module_page_vars);

        // purify the links
        $this->module_links(__CLASS__);

        //set the page content wrapper to zero padding
        //$this->core->template['content_wrapper_class'] = 'no-padding';

        //if you are not authenticated, go to checkout
        Authentication::authenticator_roles_redirect([3]);

        //base url
        $this->base_url = $this->url_up_to_module;

        $this->url_array = $this->core->module_url_array;

        //sets class-related role IDs for use in class
        /*
         * ?? [] because the key is ABSENT whenever the module is built outside
         * a page render — WelcomeEmail does exactly that to ask for the guide,
         * and a CLI script does it too. set_roles() takes `array`, so a missing
         * key is a TypeError, not a default; and the warning that precedes it is
         * echoed into whatever response is being assembled, which breaks an
         * admin's AJAX call. Matching CQ, ShortLink and KnowledgeRepo, which
         * have guarded this for a while.
         */
        $this->set_roles($session['user_roles'] ?? []);

        $this->pdf_dir = $this->core->config['site_upload_directory'] . '/bluesheets_pdfs';
        $this->pdf_dir_root = $this->core->app_root . $this->pdf_dir;

        // get frequently used user object
        $this->userObj = new User($core, $get, $post, $this->core->session);
        $this->exuserObj = new UsersExternal($core, $get, $post, $this->core->session);

        if ($this->site_domain == '') {

            $this->site_domain = $this->core->config['url'];
        }

        // instantiate the two mostly used arrays
        $this->asset_type_array = $this->asset_type_array ?? [];
        $this->asset_array = $this->asset_array ?? [];

        /*
         * sql table check
         * checks if required tables
         * if not performed this session
         * */

        /*
         * seeing as assets are varied, give the page options to drill down to specific asset types
         * */
        $asset_types = $this->get_asset_types();

        $ats = [];
        foreach ($asset_types as $asset_type) {
            $ats[$asset_type['asset_types_id']] = $asset_type['title'];
        }

        $this->optional_views_for_page = [
            'Label' => 'Choose Which Asset Types to Show',
            'options' => $ats,
            'formtype' => 'checkbox'
        ];

        $this->loader();

        $this->module_page_vars = (!is_array($module_page_vars)) ? json_decode($module_page_vars) : [];

        $this->create_nav_links($module_page_vars);


        //lockers are an add-on (1.13.6): only when CheckoutLockers is here and on
        $this->locker_integration = self::lockers_available($this->core);
        if ($this->locker_integration) {
            $class = 'estuaries_modules\\CheckoutLockers\\CheckoutLockers';
            $this->locker = new $class($this->core, $this->get, $this->post, $this->session);
        }
    }

    /*
     * Create Nav Links builds navigation based on $nav_links array and your roles
     * */
    public function create_nav_links($only_these_asset_types = [])
    {
        $nav_links = $this->get_asset_types($only_these_asset_types);

        $html[] = "<nav class='module-subnav'>
<ul>\n";
        //dump($this->url_up_to_module);
        $base_url = $this->url_up_to_module;
        foreach ($nav_links as $nav) {
            //none stored is [] (every tab shown), never explode()'s [''],
            //which the strict role check (core 2.94.1) reads as nobody
            $nav['restricted_to_roles'] = array_values(array_filter(explode(',', (string) ($nav['restricted_to_roles'] ?? ''))));

            $activecss = ($base_url == $_SERVER['REQUEST_URI']) ? 'active' : '';
            if (count($nav['restricted_to_roles']) > 0) {
                //create_nav_links() runs from the constructor, so this is in
                //the same window as the set_roles() call above.
                if ($this->is_allowed($nav['restricted_to_roles'], $this->session['user_roles'] ?? [])) {
                    $html[] = "\t<li class='{$activecss}'><a href='$base_url/type/{$nav['asset_types_id']}' target='_self'>{$nav['title']}</a></li>\n";
                }
            } else {
                $html[] = "\t<li class='{$activecss}'><a href='$base_url/type/{$nav['asset_types_id']}' target='_self'>{$nav['title']}</a></li>\n";
            }
        }
        $html[] = "</ul>
</nav>\n";

        $this->nav_links_html = implode('', $html);
    }

    /**
     * This works with the core router for ajax and routing calls
     * @param array $get
     * @param array $post
     */
    /**
     * Main request processor for handling form submissions and actions
     *
     * Routes requests based on action parameter:
     * - add: Creates new item
     * - edit: Updates existing item
     * - delete: Removes item
     * - usemethod: Calls specific method
     *
     * @param array $get GET request parameters
     * @param array $post POST request parameters
     * @return mixed Action result or false if no matching action
     */
    public function process($get = [], $post = [])
    {
        if (isset($post['action'])) {
            if ($post['action'] == 'add') { //we are adding an item
                if (!$this->may_administer_type($post['table']['asset_types']['asset_types_id'] ?? $post['asset_types_id'] ?? null)) {
                    return $this->refuse('add to this asset type');
                }
                $this->add($get, $post);
            } elseif ($post['action'] == 'edit') { //we are editing a specific item
                //the asset type edit form, whose screen checks can_administer_type()
                //and whose save did not
                if (!$this->may_administer_type($post['id'] ?? null)) {
                    return $this->refuse('edit this asset type');
                }
                $this->edit($post['id'], $get, $post);
            } elseif ($post['action'] == 'delete') { //we are deleting a specific item
                if (!($this->signed_in() && $this->is_admin)) {
                    return $this->refuse('delete that');
                }
                return $this->delete($post['id'], $get, $post);
            }
            //A fourth branch called whatever method the post named. Nothing
            //reaches process() with a usemethod (PostRouter calls a named method
            //directly, and the page render is handed an emptied post), and it
            //would have walked around REQUEST_METHODS the day something did.
        } else { //default view or other actions

            return $this->view(null, $get, $post);
        }

        return false;
    }


    /**
     * This is the local router for this classes' views.
     * It inspects the url path and matches it with a method name that starts with "rout_".
     * A method that starts with "rout_" is a view method that routes the logic and returns dressed up results.
     * @param null $id
     * @param array $get
     * @param array $post
     * @return string
     */
    /**
     * View router that matches URL path with view methods
     *
     * Looks for methods prefixed with "rout_" that match the URL path.
     * Falls back to index view if no match found.
     *
     * @param null|int $id Optional ID parameter
     * @param array $get GET request parameters
     * @param array $post POST request parameters
     * @return string Rendered view content
     */
    public function view($id = null, $get = [], $post = []): string
    {
        // if we are diving into the module, the first 'folder' in the url is the method we are calling
        if (isset($this->url_array[0])) {

            //dump($this->url_array);
            $method = 'rout_' . implode('_', $this->url_array);


            if (!method_exists($this, $method)) {

                //possible methods—up to 2'/' deep
                $try1 = "rout_{$this->url_array[0]}_{$this->url_array[1]}";
                $try2 = "rout_{$this->url_array[0]}";

                if (method_exists($this, $try1)) {

                    $method = $try1;
                    //this means the following item in the url array is the id of the bluesheet
                    $get['id'] = $this->url_array[2];
                } elseif (method_exists($this, $try2)) {
                    $method = $try2;
                    //this means the following item in the url array is the id of the bluesheet
                    $get['id'] = $this->url_array[1];
                }
            }

            if (method_exists($this, $method)) {
                return $this->$method($get, $post);
            } else {
                //The method name is built from the URL, and a flash message
                //prints raw HTML: echoing it handed anyone a link that ran
                //script on the next page a signed-in user loaded (1.11.6).
                $this->core->set_message_error('That page does not exist.');
            }
        }

        return $this->rout_index($get, $post); //index
    }

    /**
     * @param array $get
     * @param array $post
     */
    public function add($get = [], $post = [])
    {

    }

    /**
     * @param $id
     * @param array $get
     * @param array $post
     */
    public function edit($id, $get = [], $post = [])
    {
        //pre post prep
        $post = $this->pre_save_prep($post);

        //An id, never the string that came in: it is the WHERE of the update,
        //the redirect and the permission check (1.11.6).
        $asset_types_id = (int) ($post['id'] ?? $id ?? 0);
        if ($asset_types_id < 1 || !isset($post['table']) || !is_array($post['table'])) {
            $this->core->set_message_error('That asset type could not be saved.');

            return;
        }


        //update the BlueSheet
        foreach ($post['table'] as $tablename => $insert_array) {

            foreach ($insert_array as $k => $v) {
                if (!is_array($v)) {
                    $insert_array[$k] = (trim($v) == '') ? null : $v;
                }
            }

            if ($tablename === 'asset_types') {

                // are you authorized? The form this arrives from is gated, but
                // a POST does not have to come from the form — and this method
                // can reassign the type's manager, so an unchecked save hands
                // over the type itself.
                if (!$this->can_administer_type($asset_types_id)) {
                    $this->core->set_message_error('You do not have permission to edit that asset type.');
                    header("Location: " . $this->internal_links['type'] . '/' . $asset_types_id);

                    return;
                }

                //only what the type form posts (TYPE_FORM_COLUMNS)
                $insert_array = array_intersect_key((array) $insert_array, array_flip(self::TYPE_FORM_COLUMNS));
                if ($insert_array === []) {
                    $this->core->set_message_error('There was nothing to save.');

                    return;
                }

                //get old asset type to compare against
                $oldassettype = $this->get_asset_type($asset_types_id);

                //update asset type
                if ($res = $this->db->update_form($insert_array, $tablename, ['asset_types_id' => $asset_types_id])) {

                    //No assignment here. This saved the TYPE, and its user_id is
                    //the type's manager — but it went on to call
                    //assign_asset_to_user() with the type's id as though it were
                    //an asset's, handing whichever asset had that id to the
                    //manager as a permanent assignment (1.11.0).

                    $this->core->set_message_success('The asset type "' . self::esc($oldassettype['title'] ?? '') . '" has been successfully updated!');
                    header("Location: {$this->internal_links['typeadmin']}/{$asset_types_id}");
                }
            }
        }
    }

    /**
     * @param $id
     * @param array $get
     * @param array $post
     */
    public function delete($id, $get = [], $post = [])
    {

    }

    /**
     * Prepares form elements from array of values
     *
     * Converts array data into form input elements:
     * - Converts comma-separated roles to arrays
     * - Creates text inputs, textareas, checkboxes
     * - Handles user role permissions
     *
     * @param array $vars_array Values to convert to form elements
     * @return array Array of form elements
     */
    public function form_prep(array $vars_array): array
    {
        // Both columns are nullable, and on the ADD form neither key exists at
        // all — the empty-string fallback lands on the [] branch either way.
        $vars_array['restricted_to_roles'] = (trim((string) ($vars_array['restricted_to_roles'] ?? '')) > '')
            ? explode(',', $vars_array['restricted_to_roles']) : [];
        $vars_array['checkout_roles'] = (trim((string) ($vars_array['checkout_roles'] ?? '')) > '')
            ? explode(',', $vars_array['checkout_roles']) : [];

        $usr = new User($this->core, $this->get, $this->post, $this->session);
        $vars_array['title'] = $this->text('Asset Type Title', 'table[asset_types][title]', $vars_array['title'], 'title', 1, extra_styles: 'max-width: 300px;');
        $vars_array['description'] = $this->text_area('Description', 'table[asset_types][description]', $vars_array['description'], 'description', 1, verbiage: 'Descriptive or informative text that appears on the Asset Type main page.');
        $vars_array['fa_icon'] = $this->text('Font Awesome icon classes', 'table[asset_types][fa_icon]', $vars_array['fa_icon'], 'fa_icon', extra_styles: 'max-width: 300px;');
        $vars_array['user_id'] = $this->user_drop('Asset Manager','table[asset_types][user_id]', $vars_array['user_id'] ?? $this->session['user']['user_id'], 'user_id',1,verbiage: 'This user will be granted all admin access to this asset type and will be the receiver of all email notifications.');
        $vars_array['restricted_to_roles'] = implode("\n", $usr->user_roles_checkboxes('table[asset_types][restricted_to_roles]', $vars_array['restricted_to_roles'], '_base_'));
        $vars_array['can_checkout'] = $this->checkbox_single('People can check out this Asset Type.', 'table[asset_types][can_checkout]', $vars_array['can_checkout'], 'can_checkout');
        $vars_array['alt_checkout_form'] = $this->text('If another app handles this checkout (a different module), paste the url to the checkout form here.', 'table[asset_types][alt_checkout_form]', $vars_array['alt_checkout_form'], 'alt_checkout_form');
        $vars_array['asset_locations'] = $this->text_area('Type in Locations for asset to choose from for their storage location. One location per line.', 'table[asset_types][asset_locations]',implode("\n",$vars_array['asset_locations']), 'asset_locations', wysiwyg: false);
        $vars_array['checkout_roles'] = implode("\n", $usr->user_roles_checkboxes('table[asset_types][checkout_roles]', $vars_array['checkout_roles'], '_base_'));

        /*
         * if using the locker module for physical locker integration...
         *  -
         */
        if($this->locker_integration) {

            $vars_array['locker_integration'] = $this->checkbox_single('Use physical lockers to store this asset type.', 'table[asset_types][locker_integration]', $vars_array['locker_integration'], 'locker_integration');
        }


        return $vars_array;
    }

    /*
     * pre_save_prep($post)
     * method for doing anything that needs to be done to post results before inserting them into the database
     * Prepares POST data before database insertion
     *
     * Processes form data:
     * - Converts role arrays to comma-separated strings
     * - Sanitizes and validates input
     *
     * @param array $post POST data to process
     * @return array Processed data ready for database
     */
    private function pre_save_prep(array $post): array
    {
        if (isset($post['table']['asset_types']['restricted_to_roles'])) {
            $post['table']['asset_types']['restricted_to_roles'] = implode(',', $post['table']['asset_types']['restricted_to_roles']);
        }
        if (isset($post['table']['asset_types']['checkout_roles'])) {
            $post['table']['asset_types']['checkout_roles'] = implode(',', $post['table']['asset_types']['checkout_roles']);
        }
        return $post;
    }

    /*
     * module views
     * rout_* methods are the views for each page and are found and stored
     * in $this->internal_links[] array the key for each is the rest of the method name
     * after the "rout_". Those views can be accessed by putting those "names" in the browser url like so:
     *
     * rout_edittype would be https://mdseagrant.org/assets/~m/edittype
     *                                   |            |    |       |
     *                            domain name   pagename  marker  "rout_" method name
     *
     * To get that url from $this->internal_links[], you would call $this->internal_links['edittype']
     * and it would return /edittype.
     * To make the root url (/assets/~m/edittype), you would use this:
     *  $url = $this->base_url . $this->internal_links['edittype']
     *
     * rout_index is always the first page of the module
     * */

    
    /* ===================================================================== *
     *  ONE LIST, ONE SEARCH (1.11.0)                                         *
     *                                                                        *
     *  Every asset of every type this person may see, in one list, found by *
     *  one search over assets.search_text — a plain-text summary of all that *
     *  is known about each asset, rebuilt by reindex_asset() whenever any of *
     *  it changes. The old search joined every asset_log row and wanted all  *
     *  of a query's words in ONE row, so two details together ("Jamf Mac")   *
     *  never matched, and the description was never read at all.            *
     * ===================================================================== */

    /** The div the list's live controls empty and replace. */
    private const LIST_TARGET = 'am-list';
    private const LOG_TARGET  = 'am-log-list';

    /** Sort keys the request may name, mapped to columns: ORDER BY cannot be bound. */
    private const LIST_SORT = ['name' => 'x.title', 'type' => 'x.type_title', 'status' => 'status_order', 'added' => 'x.assets_id'];

    /** An asset's state, as the list and the asset page say it. */
    private const STATUSES = [
        'available' => 'Available',
        'out'       => 'Checked out',
        'assigned'  => 'Assigned',
        'inplace'   => 'In place',
        'off'       => 'Off',
    ];

    /** How many details a type may pin to show in the list. */
    public const KEY_DETAILS_MAX = 3;

    private function me(): int
    {
        return (int) ($this->session['user']['user_id'] ?? 0);
    }

    /**
     * The types this person may see: not deleted, and either unrestricted or
     * restricted to a role they hold. Site admins see every type.
     *
     * @return array<int,array>
     */
    private function visible_types(): array
    {
        $roles = array_map('intval', $this->session['user_roles'] ?? []);
        $out   = [];

        foreach ($this->get_asset_types() ?: [] as $type) {
            if ((int) ($type['deleted'] ?? 0) > 0) {
                continue;
            }
            $only = array_filter(array_map('intval', explode(',', (string) ($type['restricted_to_roles'] ?? ''))));
            if ($only && !$this->is_admin && !array_intersect($only, $roles)) {
                continue;
            }
            $out[(int) $type['asset_types_id']] = $type;
        }

        return $out;
    }

    /**
     * The list's query, unfiltered by status: one row per asset with its type,
     * its owner, its current check-out (if any, and who has it) and a status
     * worked out in SQL so it can be filtered, counted and sorted.
     *
     * A current check-out started in the past and has not ended; an
     * indefinite one (indefinite_lease) is an assignment.
     *
     * @return array{0:string,1:array}
     */
    private function list_base(array $type_ids, string $q, int $assets_id = 0): array
    {
        $bind = [];
        $in   = [];
        foreach (array_values($type_ids) as $i => $id) {
            $in[]            = ':type' . $i;
            $bind['type' . $i] = (int) $id;
        }
        if ($in === []) {
            $in[] = '0';
        }

        [$clause, $search_bind] = Search::where($q, ['a.search_text']);
        $where = $clause !== '' ? ' AND ' . $clause : '';
        $bind += $search_bind;

        if ($assets_id > 0) {
            $where .= ' AND a.assets_id = :one_asset';
            $bind['one_asset'] = $assets_id;
        }

        $sql = "SELECT a.assets_id, a.title, a.image, a.asset_types_id, a.asset_location, a.user_id,
                       a.is_active, a.can_checkout, a.date_ordered,
                       t.title AS type_title, t.fa_icon,
                       co.asset_checkout_id AS co_id, co.user_id AS co_user_id, co.to_date AS co_to,
                       co.from_date AS co_from, co.indefinite_lease AS co_indef,
                       ou.user_first AS owner_first, ou.user_last AS owner_last,
                       cu.user_first AS co_first, cu.user_last AS co_last, ue.username AS co_ext_name,
                       CASE WHEN a.is_active = 0 THEN 'off'
                            WHEN a.user_id > 0 OR co.indefinite_lease = 1 THEN 'assigned'
                            WHEN co.asset_checkout_id IS NOT NULL THEN 'out'
                            WHEN a.can_checkout > 0 THEN 'available'
                            ELSE 'inplace' END AS status,
                       CASE WHEN co.asset_checkout_id IS NOT NULL THEN co.user_id ELSE a.user_id END AS holder_id
                  FROM assets a
                  JOIN asset_types t ON t.asset_types_id = a.asset_types_id
                  LEFT JOIN asset_checkout co ON co.asset_checkout_id = (
                        SELECT c2.asset_checkout_id FROM asset_checkout c2
                         WHERE c2.assets_id = a.assets_id AND COALESCE(c2.deleted, 0) = 0
                           AND c2.from_date <= NOW() AND (c2.to_date IS NULL OR c2.to_date > NOW())
                         ORDER BY c2.from_date DESC, c2.asset_checkout_id DESC LIMIT 1)
                  LEFT JOIN users ou ON ou.user_id = a.user_id AND a.user_id > 0
                  LEFT JOIN users cu ON cu.user_id = co.user_id AND co.user_id > 0
                  LEFT JOIN users_external ue ON ue.users_external_id = co.users_external_id AND co.users_external_id > 0
                 WHERE a.deleted = 0 AND a.asset_types_id IN (" . implode(', ', $in) . "){$where}";

        return [$sql, $bind];
    }

    private function list_view(): ListView
    {
        return new ListView(__CLASS__, 'ajax_asset_list', self::LIST_TARGET,
            ['name' => 'Asset', 'type' => 'Type', 'status' => 'Status'], 'name', 'asc', 25, 'assets');
    }

    /** The filter the request asked for, checked against what it may name. */
    private function list_filter(array $src): array
    {
        $types  = $this->visible_types();
        $type   = (int) ($src['type'] ?? 0);
        $type   = isset($types[$type]) ? $type : 0;
        $status = (string) ($src['status'] ?? '');
        $status = (isset(self::STATUSES[$status]) || $status === 'mine') ? $status : '';

        return [$types, $type, $status];
    }

    /** The WHERE on the derived table for a status filter, and its binds. */
    private function status_clause(string $status): array
    {
        return match ($status) {
            ''      => ["x.status <> 'off'", []],
            'mine'  => ['x.holder_id = :holder_me', ['holder_me' => $this->me()]],
            default => ['x.status = :status_is', ['status_is' => $status]],
        };
    }

    /**
     * The list's rows: searched, filtered, sorted and paged in SQL. A FRAGMENT,
     * rendered on the page load and again by ajax_asset_list() for every live
     * search, sort and page.
     */
    private function asset_list(array $src): string
    {
        [$types, $type, $status] = $this->list_filter($src);
        $q = ListView::query($src);

        [$base, $bind]       = $this->list_base($type ? [$type] : array_keys($types), $q);
        [$filter, $fbind]    = $this->status_clause($status);
        $bind               += $fbind;

        $list  = $this->list_view();
        $count = $this->db->select("SELECT COUNT(*) AS n FROM ({$base}) x WHERE {$filter}", $bind, 1);
        $state = $list->state($src, (int) ($count['n'] ?? 0));
        $dir   = $state['dir'] === 'desc' ? 'DESC' : 'ASC';
        $order = (self::LIST_SORT[$state['sort']] ?? 'x.title') . " {$dir}, x.assets_id {$dir}";

        $rows = $this->db->select(
            "SELECT x.*, FIELD(x.status, 'available', 'out', 'assigned', 'inplace', 'off') AS status_order
               FROM ({$base}) x WHERE {$filter}
              ORDER BY {$order} LIMIT " . (int) $state['offset'] . ', ' . (int) $state['limit'],
            $bind
        );
        $rows = is_array($rows) ? $rows : [];

        $terms   = Search::terms($q);
        $terms   = array_merge($terms['words'], $terms['phrases']);
        $details = $this->key_details(array_column($rows, 'assets_id'));

        foreach ($rows as $k => $row) {
            $rows[$k] = $this->decorate_list_row($row, $details[(int) $row['assets_id']] ?? [], $terms);
        }

        return Templater::fill_template($this->module_path . '/assets/templates/content-asset-list.twig', null, [
            'rows'     => $rows,
            'controls' => $list->controls($state, ['type' => $type ?: '', 'status' => $status]),
            'state'    => $state,
            'filtered' => $q !== '' || $type > 0 || $status !== '',
        ]);
    }

    /**
     * One row as the list shows it: the status label, who has it (or where it
     * lives), its key details, and the search's words marked in the title and
     * details. Everything printed is escaped here or in the template.
     */
    private function decorate_list_row(array $row, array $details, array $terms = []): array
    {
        $row['status_label'] = self::STATUSES[$row['status']] ?? '';
        $row['url']          = $this->internal_links['asset'] . '/' . (int) $row['assets_id'];
        $row['title_html']   = self::mark((string) $row['title'], $terms);
        $row['with']         = $this->with_text($row);
        $row['details']      = [];

        foreach ($details as $detail) {
            $row['details'][] = [
                'label'      => $detail['label'],
                'value_html' => self::mark($detail['value'], $terms),
            ];
        }

        return $row;
    }

    /** "Jeannette Connors", "Anita Shelton · until Fri Oct 23", a location, or nothing. */
    private function with_text(array $row): string
    {
        $name = static fn ($first, $last) => trim(((string) $first) . ' ' . ((string) $last));

        if ($row['status'] === 'off') {
            return '';
        }
        if (!empty($row['co_id'])) {
            $who = trim((string) ($row['co_ext_name'] ?? '')) !== ''
                ? (string) $row['co_ext_name']
                : $name($row['co_first'] ?? '', $row['co_last'] ?? '');
            if (empty($row['co_indef']) && !empty($row['co_to']) && strtotime((string) $row['co_to'])) {
                $who .= ' · until ' . date('D M j', strtotime((string) $row['co_to']));
            }
            return $who;
        }
        if ((int) $row['user_id'] > 0) {
            return $name($row['owner_first'] ?? '', $row['owner_last'] ?? '');
        }

        return trim((string) ($row['asset_location'] ?? ''));
    }

    /**
     * Escape a value and mark the search's words in it, in ONE pass, so a
     * mark already inserted is never searched again ("mar" would otherwise
     * match inside the <mark> tag it just wrote).
     */
    private static function mark(string $text, array $terms): string
    {
        $html  = htmlspecialchars($text, ENT_QUOTES);
        $parts = [];

        foreach ($terms as $term) {
            $term = trim((string) $term);
            if (mb_strlen($term) >= 2) {
                $parts[] = preg_quote(htmlspecialchars($term, ENT_QUOTES), '/');
            }
        }

        if ($parts === []) {
            return $html;
        }

        return (string) preg_replace('/(' . implode('|', $parts) . ')/iu', '<mark>$1</mark>', $html);
    }

    /**
     * The pinned details of these assets, latest value per field, in one query.
     *
     * @return array<int,array<int,array{label:string,value:string}>>
     */
    private function key_details(array $assets_ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $assets_ids), fn ($i) => $i > 0)));

        if ($ids === []) {
            return [];
        }

        $bind = [];
        $in   = [];
        foreach ($ids as $i => $id) {
            $in[]             = ':asset' . $i;
            $bind['asset' . $i] = $id;
        }

        $rows = $this->db->select(
            'SELECT l.assets_id, f.asset_field_id, f.form_label, f.form_type,
                    l.text, l.long_text, l.date_value, l.boolean
               FROM asset_log l
               JOIN asset_field f ON f.asset_field_id = l.asset_field_id AND f.key_detail = 1 AND f.deleted = 0
               JOIN asset_field_groups g ON g.asset_field_groups_id = l.asset_field_groups_id
                                        AND g.featured = 1 AND g.deleted = 0
              WHERE l.assets_id IN (' . implode(', ', $in) . ') AND COALESCE(l.deleted, 0) = 0
              ORDER BY l.assets_id, f.asset_field_id, l.asset_log_id DESC',
            $bind
        );

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $aid = (int) $row['assets_id'];
            $fid = (int) $row['asset_field_id'];
            if (isset($out[$aid][$fid])) {
                continue; // the latest value won
            }
            $value = $this->field_plain_value($row);
            if ($value !== '') {
                $out[$aid][$fid] = ['label' => (string) $row['form_label'], 'value' => $value];
            }
        }

        return $out;
    }

    /**
     * A stored answer as plain text: the column its field type keeps it in,
     * a ticked checkbox as its label, a date as a date. '' for no answer.
     *
     * Static: touches no $this, which is what lets reindex_asset_for() run
     * with no AssetManager instance at all (an existing caller using
     * $this->field_plain_value(...) still works — PHP calls a static method
     * through an instance the same way).
     */
    private static function field_plain_value(array $row): string
    {
        $column = self::get_logger_storage_field_based_on_field_type($row['form_type'] ?? '');

        if ($column === 'boolean') {
            return (int) ($row['boolean'] ?? 0) > 0 ? (string) ($row['form_label'] ?? 'Yes') : '';
        }
        if ($column === 'date_value') {
            $t = strtotime((string) ($row['date_value'] ?? ''));
            return $t ? date('M j, Y', $t) : '';
        }

        $value = trim((string) ($row[$column] ?? ''));
        if ($value === '' && trim((string) ($row['long_text'] ?? '')) !== '') {
            $value = Search::to_text((string) $row['long_text']);
        }

        return $value;
    }

    /* ---------------------------------------------------------- the index */

    /**
     * Rebuild one asset's search text: its name, type, description, location,
     * owner, account, BlueSheet, who has it now, and every current detail.
     *
     * date_updated is set to itself: the column updates on any write, and a
     * reindex is not an edit anybody made.
     */
    public function reindex_asset(int $assets_id): bool
    {
        return self::reindex_asset_for($this->db, $assets_id);
    }

    /**
     * Static twin of reindex_asset(): assetmanager_update_1_11_0() in
     * updates.php has to reindex every asset through a ModuleInstaller
     * (Modules Admin's Install/Turn on, bin/estuaries migrate), which is not
     * an AssetManager and has no instance to call reindex_asset()/reindex_all()
     * on. One implementation, so the migration and the instance method
     * cannot drift.
     */
    public static function reindex_asset_for(DB $db, int $assets_id): bool
    {
        if ($assets_id < 1) {
            return false;
        }

        $asset = $db->select(
            'SELECT a.assets_id, a.title, a.description, a.asset_location, a.Bluesheets_id, a.user_id,
                    t.title AS type_title, u.user_first, u.user_last,
                    acc.account_title, acc.account_number
               FROM assets a
               LEFT JOIN asset_types t ON t.asset_types_id = a.asset_types_id
               LEFT JOIN users u ON u.user_id = a.user_id AND a.user_id > 0
               LEFT JOIN mdsg_accounts acc ON acc.mdsg_accounts_id = a.mdsg_accounts_id
              WHERE a.assets_id = :id',
            ['id' => $assets_id],
            1
        );

        if (!is_array($asset) || !isset($asset['assets_id'])) {
            return false;
        }

        $parts = [
            $asset['title'] ?? '',
            $asset['type_title'] ?? '',
            Search::to_text((string) ($asset['description'] ?? '')),
            $asset['asset_location'] ?? '',
            trim(($asset['user_first'] ?? '') . ' ' . ($asset['user_last'] ?? '')),
            trim(($asset['account_title'] ?? '') . ' ' . ($asset['account_number'] ?? '')),
        ];

        if ((int) ($asset['Bluesheets_id'] ?? 0) > 0) {
            $parts[] = 'BlueSheet ' . (int) $asset['Bluesheets_id'];
        }

        //who has it now, when that is somebody other than the owner
        $holder = $db->select(
            'SELECT u.user_first, u.user_last, ue.username
               FROM asset_checkout c
               LEFT JOIN users u ON u.user_id = c.user_id AND c.user_id > 0
               LEFT JOIN users_external ue ON ue.users_external_id = c.users_external_id AND c.users_external_id > 0
              WHERE c.assets_id = :id AND COALESCE(c.deleted, 0) = 0
                AND c.from_date <= NOW() AND (c.to_date IS NULL OR c.to_date > NOW())
              ORDER BY c.from_date DESC LIMIT 1',
            ['id' => $assets_id],
            1
        );
        if (is_array($holder) && $holder) {
            $parts[] = trim(($holder['user_first'] ?? '') . ' ' . ($holder['user_last'] ?? '') . ' ' . ($holder['username'] ?? ''));
        }

        //every current detail: label and answer, so "serial" finds a serial
        $details = $db->select(
            'SELECT f.asset_field_id, f.form_label, f.form_type, l.text, l.long_text, l.date_value, l.boolean
               FROM asset_log l
               JOIN asset_field f ON f.asset_field_id = l.asset_field_id AND f.deleted = 0
               JOIN asset_field_groups g ON g.asset_field_groups_id = l.asset_field_groups_id
                                        AND g.featured = 1 AND g.deleted = 0
              WHERE l.assets_id = :id AND COALESCE(l.deleted, 0) = 0
              ORDER BY f.asset_field_id, l.asset_log_id DESC',
            ['id' => $assets_id]
        );
        $seen = [];
        foreach (is_array($details) ? $details : [] as $row) {
            if (isset($seen[$row['asset_field_id']])) {
                continue;
            }
            $seen[$row['asset_field_id']] = true;
            $value = self::field_plain_value($row);
            if ($value !== '') {
                $parts[] = ($row['form_type'] ?? '') === 'checkbox_single' ? $value : $row['form_label'] . ': ' . $value;
            }
        }

        $text = implode("\n", array_filter(array_map('trim', array_map('strval', $parts)), fn ($p) => $p !== ''));

        return (bool) $db->update(
            'UPDATE assets SET search_text = :t, date_updated = date_updated WHERE assets_id = :id',
            ['t' => $text, 'id' => $assets_id]
        );
    }

    /** Rebuild every asset's search text. Returns how many were rebuilt. */
    public function reindex_all(): int
    {
        return self::reindex_all_for($this->db);
    }

    /** Static twin of reindex_all(), for the reason reindex_asset_for() is. */
    public static function reindex_all_for(DB $db): int
    {
        $ids = $db->select('SELECT assets_id FROM assets WHERE deleted = 0', []);
        $n   = 0;

        foreach (is_array($ids) ? $ids : [] as $row) {
            if (self::reindex_asset_for($db, (int) $row['assets_id'])) {
                $n++;
            }
        }

        return $n;
    }

    /* ---------------------------------------------------------- pages */

    /**
     * Every page's frame: the banner, its Add asset menu, and the tabs.
     *
     * $content_passed['content'] is the page; 'tab' marks the open tab. The
     * dark banner, the row of type icons and the side list are gone: types
     * are filter chips on the list, and the list is one search away anywhere.
     */
    public function get_admin_wrapper(array $content_passed, $asset_types_id = null, $assets_id = null): string
    {
        $this->core->template['content_wrapper_class'] = 'asset_manager';

        //The QR pages (check out / return) are opened on a phone from a sticker:
        //the item and its one action, without the banner and tabs.
        if (!empty($content_passed['hide_side_nav'])) {
            return "<div class='am-app am-app-bare'>" . ($content_passed['content'] ?? '') . '</div>';
        }

        $types  = $this->visible_types();
        $counts = $this->tab_counts(array_keys($types));
        $add    = [];

        foreach ($types as $id => $type) {
            if ($this->can_administer_type($id)) {
                $add[] = ['title' => $type['title'], 'url' => $this->internal_links['addasset'] . '/' . $id];
            }
        }

        return Templater::fill_template($this->module_path . '/assets/templates/page.twig', null, [
            'content'   => $content_passed['content'] ?? '',
            'tab'       => $content_passed['tab'] ?? '',
            'counts'    => $counts,
            'add'       => $add,
            'can_setup' => $this->is_admin || $this->is_types_manager || $this->manages_any_type(),
            'can_report' => $this->may_report(),
            'links'     => [
                'reports' => $this->internal_links['reports'] ?? ($this->base_url . '/reports'),
                'all'    => $this->internal_links['index'],
                'mine'   => $this->internal_links['index'] . '?status=mine',
                'out'    => $this->internal_links['index'] . '?status=out',
                'setup'  => $this->internal_links['setup'] ?? ($this->base_url . '/setup'),
                'guide'  => $this->internal_links['guide'] ?? ($this->base_url . '/guide'),
            ],
        ]);
    }

    /** The tabs' numbers: everything not switched off, yours, and out right now. */
    private function tab_counts(array $type_ids): array
    {
        [$base, $bind] = $this->list_base($type_ids, '');
        $bind['count_me'] = $this->me();

        $row = $this->db->select(
            "SELECT SUM(x.status <> 'off') AS all_n, SUM(x.holder_id = :count_me) AS mine_n, SUM(x.status = 'out') AS out_n
               FROM ({$base}) x",
            $bind,
            1
        );

        return [
            'all'  => (int) ($row['all_n'] ?? 0),
            'mine' => (int) ($row['mine_n'] ?? 0),
            'out'  => (int) ($row['out_n'] ?? 0),
        ];
    }

    /** Does this person manage at least one type? Their Setup tab is those types. */
    private function manages_any_type(): bool
    {
        $row = $this->db->select('SELECT COUNT(*) AS n FROM asset_types WHERE user_id = :me AND COALESCE(deleted, 0) = 0', ['me' => $this->me()], 1);

        return (int) ($row['n'] ?? 0) > 0;
    }

    /** All assets: the search, the type and status chips, and the list. */
    public function rout_index($get = [], $post = []): string
    {
        $this->set_area_flag('dashboard');
        $src = array_merge($this->get ?? [], $get);

        [$types, $type, $status] = $this->list_filter($src);
        $q    = ListView::query($src);
        $list = $this->list_view();

        //chip counts: types over everything not switched off; statuses within the chosen type
        [$base, $bind] = $this->list_base(array_keys($types), '');
        $by_type   = $this->db->select("SELECT x.asset_types_id, COUNT(*) AS n FROM ({$base}) x WHERE x.status <> 'off' GROUP BY x.asset_types_id", $bind) ?: [];
        [$base2, $bind2] = $this->list_base($type ? [$type] : array_keys($types), '');
        $by_status = $this->db->select("SELECT x.status, COUNT(*) AS n FROM ({$base2}) x GROUP BY x.status", $bind2) ?: [];

        $type_counts   = array_column($by_type, 'n', 'asset_types_id');
        $status_counts = array_column($by_status, 'n', 'status');

        $chip = function (int $t, string $s) use ($q): string {
            $query = array_filter(['type' => $t ?: null, 'status' => $s !== '' ? $s : null, 'q' => $q !== '' ? $q : null]);
            return $this->internal_links['index'] . ($query ? '?' . http_build_query($query) : '');
        };

        $type_chips = [['label' => 'All types', 'url' => $chip(0, $status), 'on' => $type === 0, 'n' => null]];
        foreach ($types as $id => $t) {
            $type_chips[] = ['label' => $t['title'], 'url' => $chip($id, $status), 'on' => $type === $id, 'n' => (int) ($type_counts[$id] ?? 0), 'icon' => $t['fa_icon'] ?? ''];
        }

        $status_chips = [['label' => 'Active', 'url' => $chip($type, ''), 'on' => $status === '', 'n' => null]];
        foreach (self::STATUSES as $key => $label) {
            $status_chips[] = ['label' => $label, 'url' => $chip($type, $key), 'on' => $status === $key, 'n' => (int) ($status_counts[$key] ?? 0)];
        }

        $type_info = null;
        if ($type) {
            $t = $types[$type];
            $type_info = [
                'title'       => $t['title'],
                'description' => Search::to_text((string) ($t['description'] ?? '')),
                'manager'     => (int) ($t['user_id'] ?? 0) > 0 ? $this->userObj->get_user_link($t['user_id']) : '',
                'setup'       => $this->can_administer_type($type) ? $this->internal_links['typeadmin'] . '/' . $type : null,
                'add'         => $this->can_administer_type($type) ? $this->internal_links['addasset'] . '/' . $type : null,
                'checkout'    => trim((string) ($t['alt_checkout_form'] ?? '')),
            ];
        }

        $content = Templater::fill_template($this->module_path . '/assets/templates/content-asset-index.twig', null, [
            'search'       => $list->search_box($q, 'Search every asset: a name, a serial number, a person, a room…', ['type' => $type ?: '', 'status' => $status], 'Search assets'),
            'target'       => self::LIST_TARGET,
            'list_html'    => $this->asset_list($src),
            'type_chips'   => $type_chips,
            'status_chips' => $status_chips,
            'type_info'    => $type_info,
        ]);

        $tab = match ($status) {
            'mine'  => 'mine',
            'out'   => 'out',
            default => 'all',
        };

        return $this->get_admin_wrapper(['content' => $content, 'tab' => $tab]);
    }

    /** A type's page is the list, filtered to that type, at the address it always had. */
    public function rout_type($get = [], $post = []): string
    {
        $get['type'] = (int) ($this->url_array[1] ?? 0);

        return $this->rout_index($get, $post);
    }

    /** The list's live search, sort and pager: its rows alone. */
    public function ajax_asset_list($get, $post): string
    {
        if (!$this->may_use()) {
            return $this->login_prompt();
        }

        return $this->asset_list($post);
    }

    

    /* ===================================================================== *
     *  SETUP (1.11.0)                                                        *
     *                                                                        *
     *  A type's fields shown in its sections, each section a Details section *
     *  (featured: recorded once, kept current) or a Log (recorded again and  *
     *  again). Fields are moved, removed and pinned as key details in place. *
     *  The tables are unchanged: a section still lists its fields in         *
     *  asset_field_groups.asset_type_field_ids, and a field may sit in two.  *
     * ===================================================================== */

    /**
     * The How to use tabs: who each is for, and the guide sections it holds.
     * A tab shows to a holder of one of its roles; Everyone shows to all.
     */
    private const GUIDE_TABS = [
        'everyone' => ['label' => 'Everyone',         'parts' => ['paths', 'user'], 'roles' => []],
        'admin'    => ['label' => 'Asset admins',     'parts' => ['admin'],         'roles' => ['[Asset Manager] Admin']],
        'types'    => ['label' => 'Type managers',    'parts' => ['types'],         'roles' => ['[Asset Manager] Admin', '[Asset Manager] Type Manager']],
        'reports'  => ['label' => 'Reports managers', 'parts' => ['reports'],       'roles' => ['[Asset Manager] Admin', '[Asset Manager] Reports Manager']],
    ];

    /**
     * How to use: the user guide on screen, split into a tab per role (1.11.1).
     * The welcome email sends the same partials joined, by guide_html(). A
     * site admin or the module's Admin sees every tab; a type's own manager
     * sees Type managers without holding the role.
     */
    public function rout_guide($get = [], $post = []): string
    {
        $this->set_area_flag('dashboard');

        $held = [];
        foreach ($this->module_config['roles'] ?? [] as $name => $id) {
            if (in_array((int) $id, array_map('intval', $this->session['user_roles'] ?? []), true)) {
                $held[] = $name;
            }
        }

        $tabs = [];
        foreach (self::GUIDE_TABS as $key => $tab) {
            $mine = $tab['roles'] === []
                || $this->is_admin
                || array_intersect($tab['roles'], $held)
                || ($key === 'types' && $this->manages_any_type());
            if ($mine) {
                $tabs[$key] = $tab['label'];
            }
        }

        $src = array_merge($this->get ?? [], $get);
        $for = (string) ($src['for'] ?? 'everyone');
        $for = isset($tabs[$for]) ? $for : 'everyone';

        $guide_url = $this->internal_links['guide'] ?? ($this->base_url . '/guide');
        $tab_links = [];
        foreach ($tabs as $key => $label) {
            $tab_links[] = ['label' => $label, 'url' => $guide_url . '?for=' . $key, 'on' => $key === $for];
        }

        $content = Templater::fill_template($this->module_path . '/assets/templates/content-guide.twig', null, [
            'tabs'       => count($tab_links) > 1 ? $tab_links : [],
            'guide_html' => $this->guide_parts_html(self::GUIDE_TABS[$for]['parts']),
        ]);

        return $this->get_admin_wrapper(['content' => $content, 'tab' => 'guide']);
    }

    /** Every type this person sets up, with its numbers. */
    public function rout_setup($get = [], $post = []): string
    {
        $this->set_area_flag('asset_type');

        $types = [];
        foreach ($this->visible_types() as $id => $type) {
            if (!$this->can_administer_type($id)) {
                continue;
            }
            $n = $this->db->select(
                'SELECT (SELECT COUNT(*) FROM assets WHERE asset_types_id = :t1 AND deleted = 0) AS assets,
                        (SELECT COUNT(*) FROM asset_field_groups WHERE asset_types_id = :t2 AND deleted = 0 AND featured = 1) AS details,
                        (SELECT COUNT(*) FROM asset_field_groups WHERE asset_types_id = :t3 AND deleted = 0 AND featured = 0) AS logs',
                ['t1' => $id, 't2' => $id, 't3' => $id],
                1
            );
            $types[] = [
                'id'       => $id,
                'title'    => $type['title'],
                'icon'     => $type['fa_icon'] ?? '',
                'assets'   => (int) ($n['assets'] ?? 0),
                'details'  => (int) ($n['details'] ?? 0),
                'logs'     => (int) ($n['logs'] ?? 0),
                'manager'  => (int) ($type['user_id'] ?? 0) > 0 ? $this->userObj->get_user_link($type['user_id']) : '',
                'url'      => $this->internal_links['typeadmin'] . '/' . $id,
            ];
        }

        if ($types === []) {
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        $content = Templater::fill_template($this->module_path . '/assets/templates/content-setup.twig', null, ['types' => $types]);

        return $this->get_admin_wrapper(['content' => $content, 'tab' => 'setup']);
    }

    /** One type's setup: its sections and their fields. */
    public function rout_typeadmin($get = [], $post = []): string
    {
        $this->set_area_flag('asset_type');
        $asset_types_id = (int) ($this->url_array[1] ?? 0);

        if (!$this->can_administer_type($asset_types_id)) {
            $this->core->set_message_error('You do not have permission to set up that asset type.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        $type = $this->get_asset_type($asset_types_id);
        $this->asset_type_array = $type;

        //The form builder's later requests read the type from here. It has to
        //be the CORE session: a module's $this->session is a copy, so the old
        //`$this->session['asset_types_id'] = …` never reached the next request,
        //and the builder warned "Undefined array key asset_types_id".
        $this->core->session['asset_types_id'] = $asset_types_id;

        $count = $this->db->select('SELECT COUNT(*) AS n FROM assets WHERE asset_types_id = :t AND deleted = 0', ['t' => $asset_types_id], 1);

        $content = Templater::fill_template($this->module_path . '/assets/templates/content-asset-typeadmin.twig', null, [
            'type'          => $type,
            'type_id'       => $asset_types_id,
            'assets'        => (int) ($count['n'] ?? 0),
            'manager'       => (int) ($type['user_id'] ?? 0) > 0 ? $this->userObj->get_user_link($type['user_id']) : '',
            'sections_html' => $this->setup_sections($asset_types_id),
            'links'         => $this->internal_links,
            'list_url'      => $this->internal_links['index'] . '?type=' . $asset_types_id,
            'useclass'      => __CLASS__,
        ]);

        return $this->get_admin_wrapper(['content' => $content, 'tab' => 'setup'], $asset_types_id);
    }

    /**
     * A type's sections, with their fields in order, and any field in no
     * section at all — which renders nowhere, and used to sit there unnoticed.
     */
    private function setup_sections(int $asset_types_id): string
    {
        $groups = $this->db->select(
            'SELECT * FROM asset_field_groups WHERE asset_types_id = :t AND deleted = 0 ORDER BY featured DESC, asset_field_groups_id',
            ['t' => $asset_types_id]
        ) ?: [];
        $fields = $this->db->select(
            'SELECT f.*, (SELECT COUNT(*) FROM asset_log l WHERE l.asset_field_id = f.asset_field_id AND COALESCE(l.deleted, 0) = 0) AS answers
               FROM asset_field f WHERE f.asset_types_id = :t AND f.deleted = 0',
            ['t' => $asset_types_id]
        ) ?: [];
        $by_id = array_column($fields, null, 'asset_field_id');

        $where = [];
        foreach ($groups as $g) {
            foreach (self::section_field_ids($g) as $fid) {
                $where[$fid][] = $g['title'];
            }
        }

        $sections = [];
        foreach ($groups as $g) {
            $ids  = self::section_field_ids($g);
            $rows = [];
            foreach ($ids as $i => $fid) {
                if (!isset($by_id[$fid])) {
                    continue;
                }
                $f = $by_id[$fid];
                $rows[] = [
                    'id'        => $fid,
                    'label'     => $f['form_label'],
                    'kind'      => $this->field_kind_label($f),
                    'key'       => (int) ($f['key_detail'] ?? 0) === 1,
                    'answers'   => (int) $f['answers'],
                    'also_in'   => array_values(array_diff($where[$fid] ?? [], [$g['title']])),
                    'first'     => $i === 0,
                    'last'      => $i === count($ids) - 1,
                ];
            }
            $sections[] = [
                'id'      => (int) $g['asset_field_groups_id'],
                'title'   => $g['title'],
                'details' => (int) $g['featured'] === 1,
                'fields'  => $rows,
            ];
        }

        $orphans = [];
        foreach ($fields as $f) {
            if (!isset($where[$f['asset_field_id']])) {
                $orphans[] = ['id' => (int) $f['asset_field_id'], 'label' => $f['form_label'], 'kind' => $this->field_kind_label($f), 'answers' => (int) $f['answers']];
            }
        }

        $keys = 0;
        foreach ($fields as $f) {
            $keys += (int) ($f['key_detail'] ?? 0);
        }

        return Templater::fill_template($this->module_path . '/assets/templates/content-setup-sections.twig', null, [
            'sections' => $sections,
            'orphans'  => $orphans,
            'type_id'  => $asset_types_id,
            'useclass' => __CLASS__,
            'keys'     => $keys,
            'max_keys' => self::KEY_DETAILS_MAX,
        ]);
    }

    /** @return int[] a section's field ids, in its order */
    private static function section_field_ids(array $group): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) ($group['asset_type_field_ids'] ?? ''))), fn ($i) => $i > 0));
    }

    /** "text", "one of Intune, Jamf, None", "checkbox", "date", "a person". */
    private function field_kind_label(array $field): string
    {
        $options = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) ($field['form_options'] ?? '')) ?: [])));

        return match ($field['form_type'] ?? '') {
            'checkbox_single'                  => 'checkbox',
            'date_picker'                      => 'date',
            'user_drop'                        => 'a person',
            'wysiwyg', 'text_area'             => 'long text',
            'radiobuttons', 'type_ahead_select', 'select_drop'
                => $options ? 'one of ' . implode(', ', array_slice($options, 0, 4)) . (count($options) > 4 ? '…' : '') : 'a choice',
            default                            => 'text',
        };
    }

    /** The section a request names, if this person may change its type. */
    private function section_for_change(array $post): ?array
    {
        $group = $this->get_field_group((int) ($post['asset_field_groups_id'] ?? 0));

        if (!is_array($group) || !isset($group['asset_field_groups_id']) || !$this->may_administer_type($group['asset_types_id'])) {
            return null;
        }

        return $group;
    }

    /** Move a field one place up or down in its section. */
    public function ajax_section_field_move($get, $post): string
    {
        //nobody signed in is refused before the database is asked anything
        if (!$this->signed_in()) {
            return $this->refuse('change this asset type');
        }
        $group = $this->section_for_change($post);
        if ($group === null) {
            return $this->refuse('change this asset type');
        }

        $ids = self::section_field_ids($group);
        $at  = array_search((int) ($post['asset_field_id'] ?? 0), $ids, true);
        $to  = ($post['direction'] ?? '') === 'down' ? $at + 1 : $at - 1;

        if ($at !== false && $to >= 0 && $to < count($ids)) {
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            $this->db->update('UPDATE asset_field_groups SET asset_type_field_ids = :ids WHERE asset_field_groups_id = :g',
                ['ids' => implode(',', $ids), 'g' => (int) $group['asset_field_groups_id']]);
        }

        return $this->setup_sections((int) $group['asset_types_id']);
    }

    /**
     * Take a field out of a section. The field and every answer already given
     * to it stay; it stops appearing in this section's form and display. A
     * field left in no section is listed below the sections, so it is not lost.
     */
    public function ajax_section_field_remove($get, $post): string
    {
        //nobody signed in is refused before the database is asked anything
        if (!$this->signed_in()) {
            return $this->refuse('change this asset type');
        }
        $group = $this->section_for_change($post);
        if ($group === null) {
            return $this->refuse('change this asset type');
        }

        $remove = (int) ($post['asset_field_id'] ?? 0);
        $ids    = array_values(array_filter(self::section_field_ids($group), fn ($i) => $i !== $remove));

        $this->db->update('UPDATE asset_field_groups SET asset_type_field_ids = :ids WHERE asset_field_groups_id = :g',
            ['ids' => implode(',', $ids), 'g' => (int) $group['asset_field_groups_id']]);

        return $this->setup_sections((int) $group['asset_types_id']);
    }

    /** Put a field that is in no section into one. */
    public function ajax_section_field_add($get, $post): string
    {
        //nobody signed in is refused before the database is asked anything
        if (!$this->signed_in()) {
            return $this->refuse('change this asset type');
        }
        $group = $this->section_for_change($post);
        $field = (int) ($post['asset_field_id'] ?? 0);

        if ($group === null || $this->field_type_id($field) !== (int) $group['asset_types_id']) {
            return $this->refuse('change this asset type');
        }

        $ids = self::section_field_ids($group);
        if (!in_array($field, $ids, true)) {
            $ids[] = $field;
            $this->db->update('UPDATE asset_field_groups SET asset_type_field_ids = :ids WHERE asset_field_groups_id = :g',
                ['ids' => implode(',', $ids), 'g' => (int) $group['asset_field_groups_id']]);
        }

        return $this->setup_sections((int) $group['asset_types_id']);
    }

    /**
     * Pin or unpin a field as one of its type's key details, the ones the list
     * shows. At most KEY_DETAILS_MAX per type; pinning a fourth is refused
     * with the reason rather than quietly unpinning another.
     */
    public function ajax_field_key_detail($get, $post): string
    {
        //nobody signed in is refused before the database is asked anything
        if (!$this->signed_in()) {
            return $this->refuse('change this asset type');
        }
        $field_id = (int) ($post['asset_field_id'] ?? 0);
        $type_id  = $this->field_type_id($field_id);

        if ($type_id === null || !$this->may_administer_type($type_id)) {
            return $this->refuse('change this asset type');
        }

        $pin  = (int) ($post['pin'] ?? 0) === 1;
        $note = '';

        if ($pin) {
            $n = $this->db->select('SELECT COUNT(*) AS n FROM asset_field WHERE asset_types_id = :t AND key_detail = 1 AND deleted = 0 AND asset_field_id <> :f',
                ['t' => $type_id, 'f' => $field_id], 1);
            if ((int) ($n['n'] ?? 0) >= self::KEY_DETAILS_MAX) {
                $pin  = null;
                $note = "<div class='alert alert-warning am-setup-note'>A type shows at most " . self::KEY_DETAILS_MAX
                      . ' key details. Unpin one first.</div>';
            }
        }

        if ($pin !== null) {
            $this->db->update('UPDATE asset_field SET key_detail = :k WHERE asset_field_id = :f', ['k' => $pin ? 1 : 0, 'f' => $field_id]);
        }

        return $note . $this->setup_sections($type_id);
    }

    /**
     * The type the form builder is working on: the request's, else the one the
     * setup page stored in the core session. See rout_typeadmin().
     */
    private function builder_type(array $post = []): ?int
    {
        $id = $post['asset_types_id'] ?? $this->core->session['asset_types_id'] ?? null;

        return ($id !== null && (int) $id > 0) ? (int) $id : null;
    }

    /**
     * Handles the edit view for an asset type
     *
     * Displays form for editing asset type properties including:
     * - Basic asset type information (title, description, etc)
     * - Field and form group configuration
     * - Associated assets listing
     *
     * Requires admin privileges or being the asset manager to access edit capabilities.
     *
     * @return string Rendered HTML content for the edit form
     */
    public function rout_edittype()
    {
        // Set toolbar mode to edit type view
        $toolbar_type = $this->set_area_flag('edittype');

        // Set up basic template variables
        $temp['is_admin'] = $this->is_admin ?? null;
        $temp['url'] = $this->base_url;
        $temp['active_asset_types'] = "tab-active";
        $temp['action'] = "edit";
        $asset_types_id = $this->url_array[1];
        $this->core->session['asset_types_id'] = $asset_types_id;

        /*        $temp['asset_menu'] = $this->create_asset_type_menu($this->module_page_vars, $this->url_array[1]);*/

        // Load asset type data including fields, forms and assets
        $asset_type_arr = $this->get_asset_type($this->url_array[1]);
        $this->asset_type_array = $asset_type_arr;

        // Grant admin rights if user is asset manager
        if ($this->asset_type_array['user_id'] == $this->session['user']['user_id']) {
            $this->is_admin = true;
        }

        // are you authorized? This form used to render for anyone signed in,
        // and edit() saved what it posted without a check of its own.
        if (!$this->can_administer_type($asset_types_id)) {
            $this->core->set_message_error('You do not have permission to edit that asset type.');
            header("Location: " . $this->internal_links['type'] . '/' . $asset_types_id);

            return '';
        }

        // Prepare form data and remove unnecessary array elements
        $temp['asset_type'] = $this->form_prep($asset_type_arr);
        $temp['lockers'] = $this->locker_integration;
        unset($temp['asset_type']['fields']);
        unset($temp['asset_type']['field_groups']);
        unset($temp['asset_type']['assets']);
        $temp['fields'] = $asset_type_arr['fields'];
        $temp['field_groups'] = $asset_type_arr['field_groups'];
        $temp['assets'] = $asset_type_arr['assets'];

        // Render edit form template
        $wrap_temp['content'] = Templater::fill_template($this->module_path . '/assets/templates/form-asset-type.twig',
            null, $temp);
        $wrap_temp['content'] = $this->wrap_form($wrap_temp['content'], 'edit', $this->url_array[1], 'estuaries_modules\\AssetManager');

        return $this->get_admin_wrapper($wrap_temp, $asset_types_id);
    }

    /**
     * Unfinished: there is no form for creating an asset type.
     *
     * What this built was a second copy of the edit form — same template, same
     * 'edit' action as rout_edittype — behind a message saying no creation form
     * exists, with the render unreachable after an early return. Rather than
     * expose a duplicate edit path that has never run, it keeps saying so.
     *
     * New asset types are added directly to the asset_types table for now.
     *
     * @return string
     */
    public function rout_typeforms(): string
    {
        // Set toolbar mode to form editor
        $toolbar_type = $this->set_area_flag('edit_asset');

        $asset_types_id = $this->url_array[1] ?? null;

        if (!$this->can_administer_type($asset_types_id)) {
            $this->core->set_message_error('You do not have permission to administer that asset type.');
            header('Location: ' . $this->internal_links['index']);

            return '';
        }

        $this->core->set_message_error('Sorry, there is no asset type creation form available.');
        header('Location: ' . $this->internal_links['edittype'] . '/' . $asset_types_id);

        return '';
    }

    // for future type deletion
    public function rout_deletetype()
    {

        return '[delete type]' . $this->url_array[1];
    }


    /**
     * One asset: what it is and where it stands in the first lines, its
     * details as sections, its purchase, its history and its logs (1.11.0).
     */
    public function rout_asset(array $get = [], array $post = []): string
    {
        $this->set_area_flag('asset');

        $assets_id = (int) ($this->url_array[1] ?? 0);
        $asset_arr = $assets_id > 0 ? $this->get_asset($assets_id) : [];

        if (!is_array($asset_arr) || !isset($asset_arr['assets_id']) || (int) ($asset_arr['deleted'] ?? 0) > 0) {
            $this->core->set_message_error('That asset does not exist.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        $this->asset_array = $asset_arr;
        $asset_type        = $this->get_asset_type($asset_arr['asset_types_id']);
        $this->asset_type_array = $asset_type;

        if (!isset($this->visible_types()[(int) $asset_arr['asset_types_id']])) {
            $this->core->set_message_error('That asset is not one you can see.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        $may_edit = $this->can_administer_type($asset_arr['asset_types_id']);

        //status and who has it, worked out the way the list does
        [$base, $bind] = $this->list_base([(int) $asset_arr['asset_types_id']], '', $assets_id);
        $row = $this->db->select("SELECT x.* FROM ({$base}) x", $bind, 1) ?: [];
        $status = $row['status'] ?? 'inplace';

        $account = $this->get_accounts($asset_arr['mdsg_accounts_id']);
        $bluesheet = null;
        if ((int) ($asset_arr['Bluesheets_id'] ?? 0) > 0) {
            $bs = $this->db->select('SELECT Bluesheets_id, title FROM Bluesheets WHERE Bluesheets_id = :id', ['id' => (int) $asset_arr['Bluesheets_id']], 1);
            $bluesheet = [
                'id'    => (int) $asset_arr['Bluesheets_id'],
                'title' => (string) ($bs['title'] ?? ''),
                'url'   => '/bluesheets/m~/bluesheet/' . (int) $asset_arr['Bluesheets_id'],
            ];
        }

        //check out or return: the QR page's own flow, which works from a desk too
        $checkout_url = $this->core->full_base_web_url . $asset_arr['checkout_link'];
        $checkout = null;
        if ((int) $asset_arr['can_checkout'] > 0 && (int) ($asset_type['can_checkout'] ?? 0) > 0 && $status !== 'assigned' && $status !== 'off') {
            $mine = (int) ($row['co_user_id'] ?? 0) === $this->me();
            //a type booked by another module (vehicles and rooms, in Vehicles &
            //rooms) is booked there, not checked out here
            $booked_elsewhere = trim((string) ($asset_type['alt_checkout_form'] ?? '')) !== '';
            $checkout = match (true) {
                $booked_elsewhere       => ['label' => 'Book it', 'url' => $checkout_url],
                $status === 'available' => ['label' => 'Check out', 'url' => $checkout_url],
                $mine                   => ['label' => 'Return it', 'url' => $checkout_url],
                default                 => null,
            };
        }

        $sections = [];
        foreach ($asset_arr['extra_fields'] ?? [] as $title => $entries) {
            $sections[] = ['title' => $title, 'entries' => $entries];
        }

        $logs = [];
        foreach ($this->get_log_list($assets_id) as $log) {
            $last = $this->db->select(
                'SELECT MAX(date_logged) AS d FROM asset_log WHERE assets_id = :a AND asset_field_groups_id = :g AND COALESCE(deleted, 0) = 0',
                ['a' => $assets_id, 'g' => (int) $log['asset_field_groups_id']],
                1
            );
            $log['last'] = !empty($last['d']) ? date('M j, Y', strtotime((string) $last['d'])) : '';
            $logs[] = $log;
        }

        $history = $this->db->select(
            'SELECT c.from_date, c.to_date, c.indefinite_lease, c.checkout_reason, c.deny_reason,
                    u.user_first, u.user_last, ue.username
               FROM asset_checkout c
               LEFT JOIN users u ON u.user_id = c.user_id AND c.user_id > 0
               LEFT JOIN users_external ue ON ue.users_external_id = c.users_external_id AND c.users_external_id > 0
              WHERE c.assets_id = :a AND COALESCE(c.deleted, 0) = 0
              ORDER BY c.from_date DESC LIMIT 12',
            ['a' => $assets_id]
        ) ?: [];
        foreach ($history as $k => $h) {
            $who = trim((string) ($h['username'] ?? '')) !== '' ? (string) $h['username'] : trim(($h['user_first'] ?? '') . ' ' . ($h['user_last'] ?? ''));
            $from = strtotime((string) $h['from_date']);
            $to   = $h['to_date'] ? strtotime((string) $h['to_date']) : null;
            $history[$k]['what'] = ((int) $h['indefinite_lease'] > 0 ? 'Assigned to ' : 'Checked out by ') . ($who !== '' ? $who : 'someone');
            $history[$k]['when'] = ($from ? date('M j, Y', $from) : '') . ($to ? ' – ' . date('M j, Y', $to) : ' – now');
        }

        $content = Templater::fill_template($this->module_path . '/assets/templates/content-asset.twig', null, [
            //the description is editor HTML, printed |raw: sanitized on read
            'asset'        => ['description' => SafeHtml::rich((string) ($asset_arr['description'] ?? ''))] + $asset_arr,
            'type'         => $asset_type,
            'status'       => $status,
            'status_label' => self::STATUSES[$status] ?? '',
            'with'         => $row ? $this->with_text($row) : '',
            'since'        => !empty($row['co_from']) ? date('M Y', strtotime((string) $row['co_from'])) : '',
            'sections'     => $sections,
            'bluesheet'    => $bluesheet,
            'account'      => (is_array($account) && $account) ? "{$account[0]['account_title']} ({$account[0]['account_number']})" : '',
            'ordered'      => !empty($asset_arr['date_ordered']) ? date('M j, Y', strtotime((string) $asset_arr['date_ordered'])) : '',
            'checkout'     => $checkout,
            'qr'           => (int) $asset_arr['can_checkout'] > 0
                ? $this->asset_link_qrcode_download_button($asset_arr['title'], 'Scan to check out.', $checkout_url, 'The QR code that opens check-out and return')
                : '',
            'history'      => $history,
            'logs'         => $logs,
            'may_edit'     => $may_edit,
            'reports_url'  => ($this->is_reporter ?? false) && $logs ? $this->internal_links['assetreports'] . '/' . $assets_id : null,
            'links'        => $this->internal_links,
            'type_url'     => $this->internal_links['index'] . '?type=' . (int) $asset_arr['asset_types_id'],
            'useclass'     => __CLASS__,
            'active_button'=> $may_edit ? ((int) $asset_arr['is_active'] > 0 ? $this->button_deactivate($assets_id) : $this->button_activate($assets_id)) : '',
        ]);

        return $this->get_admin_wrapper(['content' => $content, 'tab' => 'all'], $asset_arr['asset_types_id'], $assets_id);
    }

    public function button_check_out_in($assets_id,$out_in = 'out')
    {
        $icon = ($out_in=='out') ? '<i class="fa-solid fa-plane-departure"></i> Check Out' : '<i class="fa-solid fa-plane-arrival"></i> Check In';
        if(isset($asset_type["alt_checkout_form"]) && $asset_type["alt_checkout_form"] > '') {
            $link = $this->core->full_base_web_url . $asset_type["alt_checkout_form"];
        } else {
            $link = $this->core->full_base_web_url . $this->internal_links['assetcheckout'] . "/$assets_id";
        }

        return '<a href="' . $link . '" class="btn btn-primary">'.$icon.'</a>';
    }

    public function rout_addasset()
    {

        $toolbar_type = $this->set_area_flag('addasset');

        $temp['is_admin'] = $this->is_admin ?? null;
        $temp['url'] = $this->base_url;
        $temp['active_asset_types'] = "tab-active";

        if (isset($this->url_array[1])) {

            $asset_types_id = $this->url_array[1] ?? $this->core->session['asset_types_id'] ?? null;

            if ($asset_types_id) {

                /*
                 * get asset type array
                 * */
                $asset_type = $this->get_asset_type($asset_types_id);
                $this->asset_type_array = $asset_type;

                // if I am the asset manager, I get admin rights to this asset
                if($this->asset_type_array['user_id']==$this->session['user']['user_id']) {
                    $this->is_admin = true;
                }


                // are you authorized? rout_editasset has always asked this;
                // the add form rendered for anyone signed in.
                if (!$this->is_admin) {
                    $this->core->set_message_error('You do not have permission to add an asset to that type.');
                    header('Location: ' . $this->internal_links['type'] . '/' . $asset_types_id);

                    return '';
                }


                // set up the basic asset form
                $temp['asset'] = $this->dress_asset_form($asset_type);

                $temp['action'] = 'Add';

                // get featured forms
                $forms = [];
                foreach ($asset_type['field_groups'] as $k => $form) {
                    // capture featured
                    //dump($form);
                    if ($form['featured'] > 0) {

                        $forms[$form['asset_field_groups_id']] = $this->create_asset_field_groups_form(null, $form, null, $form['featured']);
                    }
                }

                $temp['extraforms'] = implode('', $forms);
                $wrap_temp['content'] = Templater::fill_template($this->module_path . '/assets/templates/form-asset.twig',
                    null, $temp);

                return $this->get_admin_wrapper($wrap_temp, $asset_types_id);
            } else {
                $this->core->set_message_error('That asset doesn\'t exist.');

                header('Location: ' . $this->internal_links['index']);
            }

        }


        //insert them into
        return __METHOD__;
    }

    public function rout_editasset()
    {

        $toolbar_type = $this->set_area_flag('editasset');

        $temp['is_admin'] = $this->is_admin ?? null;
        $temp['url'] = $this->base_url;
        $temp['active_asset_types'] = "tab-active";

        if (isset($this->url_array[1])) {

            $assets_id = $this->url_array[1];

            //get asset data
            $asset = $this->get_asset($assets_id);
            $this->asset_array = $asset;

            if ($asset_types_id = $asset['asset_types_id'] ?? $this->core->session['asset_types_id'] ?? null) {

                //get asset type data
                $asset_type = $this->get_asset_type($asset_types_id);
                $this->asset_type_array = $asset_type;

                // if I am the asset manager, I get admin rights to this asset
                if($this->asset_type_array['user_id']==$this->session['user']['user_id']) {
                    $this->is_admin = true;
                }

                // are you authorized?
                if($this->is_admin) {

                    //for use in header title
                    //printed |raw, beside the copy form's "&mdash; copy of": escaped here
                    $temp['headertitle'] = htmlspecialchars((string) $asset['title']);

                    // set up the basic asset form
                    $temp['asset'] = $this->dress_asset_form($asset_type,$asset);

                    $temp['action'] = 'Edit';

                    // get featured forms
                    $forms = [];
                    foreach ($asset_type['field_groups'] as $k => $form) {
                        // capture featured
                        //dump($form);
                        if ($form['featured'] > 0) {

                            $forms[$form['asset_field_groups_id']] = $this->create_asset_field_groups_form(null, $form, $assets_id, $form['featured'], null);
                        }
                    }

                    $temp['extraforms'] = implode('', $forms);
                    $wrap_temp['content'] = Templater::fill_template($this->module_path . '/assets/templates/form-asset.twig',
                        null, $temp);

                    return $this->get_admin_wrapper($wrap_temp, $asset_types_id, $assets_id);
                }
                header('Location: ' . $this->internal_links['index']);

            } else {
                $this->core->set_message_error('That asset doesn\'t exist.');

                header('Location: ' . $this->internal_links['index']);
            }

        }


        //insert them into
        return __METHOD__;
    }

    /**
     * The Add form, pre-filled from an existing asset, as a starting point.
     *
     * Nothing is copied on disk. The form is the ordinary add form with the
     * source's values in it and an EMPTY assets_id, so saving goes through
     * save_asset()'s insert branch and makes a new asset; leaving the page
     * makes nothing. That is also why the source's checkout history and its
     * log entries stay where they are — they are rows about the source, and
     * only the form's own fields come across.
     *
     * Three values are deliberately NOT carried:
     *   - the owner: save_asset() turns an owner into an indefinite checkout,
     *     which would start the copy's checkout history with a loan nobody made;
     *   - is_active: a copy is a new asset in use, whatever the source is now;
     *   - the title as-is: "(copy)" is appended so two identical titles cannot
     *     be saved by accident and confused in every list.
     *
     * The featured field groups ARE pre-filled — they render inside this form
     * as part of the asset (serial numbers, specs, checklists), not as its log.
     */
    public function rout_duplicateasset()
    {
        $this->set_area_flag('addasset');

        $temp['is_admin'] = $this->is_admin ?? null;
        $temp['url'] = $this->base_url;
        $temp['active_asset_types'] = "tab-active";

        $source_id = (int) ($this->url_array[1] ?? 0);
        $source = $source_id > 0 ? $this->get_asset($source_id) : [];

        if (empty($source['assets_id'])) {
            $this->core->set_message_error('That asset doesn\'t exist, so there is nothing to duplicate.');
            header('Location: ' . $this->internal_links['index']);

            return '';
        }

        $asset_types_id = $source['asset_types_id'];
        $asset_type = $this->get_asset_type($asset_types_id);
        $this->asset_type_array = $asset_type;

        // the same gate as rout_addasset(): adding to this type is what a duplicate does
        if (($this->asset_type_array['user_id'] ?? null) == ($this->session['user']['user_id'] ?? null)) {
            $this->is_admin = true;
        }

        if (!$this->is_admin) {
            $this->core->set_message_error('You do not have permission to add an asset to that type.');
            header('Location: ' . $this->internal_links['type'] . '/' . $asset_types_id);

            return '';
        }

        $temp['headertitle'] = '&mdash; copy of ' . htmlspecialchars((string) $source['title']);
        $temp['asset'] = $this->dress_asset_form($asset_type, self::duplicate_values($source));
        $temp['action'] = 'Add';

        $forms = [];
        foreach ($asset_type['field_groups'] as $form) {
            if ($form['featured'] > 0) {
                //The SOURCE's id here only chooses which values pre-fill the
                //fields. The form posts no asset id of its own for these — the
                //common[assets_id] above is empty, so save_log() files them
                //against the new asset.
                $forms[$form['asset_field_groups_id']] = $this->create_asset_field_groups_form(null, $form, $source_id, $form['featured']);
            }
        }

        $temp['extraforms'] = implode('', $forms);
        $wrap_temp['content'] = Templater::fill_template($this->module_path . '/assets/templates/form-asset.twig',
            null, $temp);

        return $this->get_admin_wrapper($wrap_temp, $asset_types_id);
    }

    /**
     * The values a duplicate starts from. See rout_duplicateasset() for why
     * each change is made.
     */
    public static function duplicate_values(array $source): array
    {
        $values = $source;

        unset($values['assets_id'], $values['date_added'], $values['date_updated'], $values['extra_fields'],
            $values['checkout_link'], $values['alt_checkout_form']);

        $values['user_id']   = 0;
        $values['is_active'] = 1;
        $values['title']     = trim((string) ($source['title'] ?? '')) . ' (copy)';

        return $values;
    }

    /* * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * *
     * Receiving end of checkout
     * rout for the QR Codes
     *
     * Checks if the item is checked in.
     *  if it is:
     *          1. asks if you are sure you want to check it out
     *          2. then it checks out the item to the person logged in
     *  if it's checked out:
     *          1. checks if this is the person that checked it out
     *              if so:
     *                  1. asks if they want to check it back in
     *                  2. checks it back in.
     *              if not:
     *                  displays a link to the person that has and the date it was checked out
     *
     * This view is meant to be viewed in a new window, so it uses the
     * $core->config['use_min_page_wrap'] minimalist page wrapper
     * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * * */
    public function rout_assetcheckout(): string
    {

        $temp['is_admin'] = $this->is_admin ?? null;
        $temp['url'] = $this->base_url;
        $temp['active_asset_types'] = "tab-active";

        // set the unique Id for later
        $uuid = $this->get_uuid();

        // minimalist page wrapper
        $this->core->config['use_min_page_wrap'] = true;
        if (isset($this->url_array[1])) {

            $assets_id = (int) $this->url_array[1];

            /*
             * get all info and assets attached to this asset type
             * */
            $asset_arr = $this->get_asset($assets_id);
            $this->asset_array = $asset_arr;

            if (isset($asset_arr['assets_id'])) {

                $temp['asset'] = $asset_arr;

                // get asset type array
                $asset_type = $this->get_asset_type($asset_arr['asset_types_id']);
                $this->asset_type_array = $asset_type;
                $temp['asset_type'] = $asset_type;


                $this->session['uuid'] = $uuid;
                $_SESSION['uuid'] = $uuid;

                // is this available for checkout?
                if ($temp['asset']['user_id'] > 0) {


                    // if asset is assigned to someone, it is not available for checkout
                    $person = $this->userObj->get_user_link($temp['asset']['user_id']);

                    // redirect with message
                    $this->core->set_message_error(self::esc($asset_arr['title']) . " is assigned to $person and is not available for checking out.");
                    header("Location: " . $this->internal_links['asset'] . '/' . $assets_id);

                } elseif ($asset_type['can_checkout'] == 1 && $asset_arr['can_checkout'] == 1) {

                    // see if it's checked out
                    $checkedoutby = $this->checked_out_by_who($asset_arr);

                    // if checked out
                    if (isset($checkedoutby)) {

                        // in this array, there are two keys—user_id and users_external_id
                        $user_id = $checkedoutby['user_id'];
                        $users_external_id = $checkedoutby['users_external_id'];
                        $asset_checkout_id = $checkedoutby['asset_checkout_id'];

                        // if it's an external user, it's not me. Get the link
                        if ($users_external_id > 0) {
                            $ue = new UsersExternal($this->core, $this->get, $this->post);
                            $user_link = $ue->get_user_link($users_external_id);
                            $submitterlink = $this->userObj->get_user_link($checkedoutby['submitter_user_id']);
                            $temp['message'] = "This has been checked out for $user_link by $submitterlink.";

                            //set button
                            $temp['action_button'] = "<button onclick='window.close()' class='btn btn-default' >Close</button>";

                        } elseif ($user_id <> $this->session['user']['user_id']) { // it's an internal user—did I check it out?

                            // it was not. Get user link and set message
                            $user_link = $this->userObj->get_user_link($user_id);
                            $temp['message'] = "This has been checked out by $user_link.";

                            //set button
                            $temp['action_button'] = "<button onclick='window.close()' class='btn btn-default' >Close</button>";

                        } else {

                            // it's me, ask if I want to check it back in
                            $checkout_message = $this->session['checkout_message'] ?? null;
                            unset($this->session['checkout_message']);
                            // it was checked out by me, ask if they want to check back in
                            $temp['message'] = $checkout_message ?? "<div style='margin: 20px auto;font-size: 6em; color: green'><i class='fa-regular fa-check-circle'></i></div>You have checked this out. Do you want to check it back in?";
                            $temp['form'] = $this->hidden('assets_id', $assets_id, 'assets_id');
                            $temp['form'] .= $this->hidden('asset_checkout_id', $asset_checkout_id, 'asset_checkout_id');
                            $temp['form'] .= $this->hidden('checkin', $assets_id, 'checkout');
                            $temp['form'] .= $this->hidden('confirm', $uuid, 'confirm');
                            $temp['form'] .= $this->hidden('user_id', $this->session['user']['user_id'], 'user_id');

                            //set button
                            $temp['action_button'] = "<button type='submit' class='btn btn-primary'>Return it</button> <a href='{$this->internal_links['asset']}/$assets_id' class='btn btn-outline-secondary' >Not now</a>";

                        }


                    } elseif(isset($this->session['checkedin'])) {

                        //if you just came back from checking it
                        $temp['message'] = $this->session['checkedin'];

                        //set button
                        $temp['action_button'] = "<a href='{$this->internal_links['asset']}/$assets_id' class='btn btn-default' >Done</a>";

                        unset($this->session['checkedin']);

                    } elseif (($why = $this->checkout_refusal($asset_arr, $asset_type)) !== null) {

                        //not checked out, but not for this person: the same rule
                        //save_checkin_out() applies, so the page never offers a
                        //check-out the handler will refuse (1.11.6)
                        $temp['message'] = $why;
                        $temp['action_button'] = "<a href='{$this->internal_links['asset']}/$assets_id' class='btn btn-default' >Back</a>";

                    } else { // it is not checked out

                        // ask if you want to check it out
                        $temp['message'] = 'This is available for checkout. Do you wish to check it out?';

                        $temp['form'] = $this->text_area('Reason for checkout', 'checkout_reason', null, 'checkout_reason', 1, wysiwyg: false);
                        $temp['form'] .= $this->mdsg_accounts_id_drop('What account or grant are you using this for?', 'mdsg_accounts_id', $asset_arr['mdsg_accounts_id'], 'mdsg_accounts_id', 1, 'If you are unsure, leave the selection as-is or choose "State Account"');
                        $temp['form'] .= $this->hidden('assets_id', $assets_id, 'assets_id');
                        $temp['form'] .= $this->hidden('checkout', $assets_id, 'checkout');
                        $temp['form'] .= $this->hidden('confirm', $uuid, 'confirm');
                        $temp['form'] .= $this->hidden('user_id', $this->session['user']['user_id'], 'user_id');

                        //set button
                        $temp['action_button'] = "<button type='submit' class='btn btn-primary'>Check it out to me</button> <a href='{$this->internal_links['asset']}/$assets_id' class='btn btn-outline-secondary' >Not now</a>";
                    }


                    //slap that content into a template
                    $wrap_temp['content'] = Templater::fill_template($this->module_path . '/assets/templates/content-assetcheckout.twig', null, $temp);
                    $wrap_temp['hide_side_nav'] = true;

                    return $this->get_admin_wrapper($wrap_temp, $asset_arr['asset_types_id'], $assets_id);

                } else {

                    // redirect with message
                    $this->core->set_message_error(self::esc($asset_arr['title']) . ' is not available for checking out.');
                    header("Location: " . $this->internal_links['asset'] . '/' . $assets_id);
                }
            } else {
                $this->core->set_message_error('That asset doesn\'t exist.');

                header('Location: ' . $this->internal_links['index']);
            }

        }


        return '';
    }

    public function rout_assetlogs($get = [], $post = []): string
    {

        $toolbar_type = $this->set_area_flag('assetreports');

        $temp['is_admin'] = $this->is_admin ?? null;
        $temp['url'] = $this->base_url;
        $temp['active_asset_types'] = "tab-active";

        if (isset($this->url_array[1])) {

            $assets_id = $this->url_array[1];
            $asset_arr = $this->get_asset($assets_id);
            $this->asset_array = $asset_arr;
            $asset_type = $this->get_asset_type($asset_arr['asset_types_id']);
            $this->asset_type_array = $asset_type;
            $temp['asset'] = $asset_arr;
            $temp['logs_list'] = $this->get_log_list($assets_id);

            $wrap_temp['content'] = Templater::fill_template($this->module_path . '/assets/templates/content-assetlogs.twig',
                null, $temp);

            return $this->get_admin_wrapper($wrap_temp, $asset_arr['asset_types_id'], $assets_id);

        } else {
            $this->core->set_message_error('That asset doesn\'t exist.');

            header('Location: ' . $this->internal_links['index']);
        }

        return '';
    }

    public function rout_assetreports($get = [], $post = []): string
    {

        $toolbar_type = $this->set_area_flag('assetreports');

        $temp['is_admin'] = $this->is_admin ?? null;
        $temp['url'] = $_SERVER['REQUEST_URI'];
        $temp['active_asset_types'] = "tab-active";

        if (isset($this->url_array[1])) {

            $assets_id = $this->url_array[1];
            $asset_arr = $this->get_asset($assets_id);
            $this->asset_array = $asset_arr;
            $asset_type = $this->get_asset_type($asset_arr['asset_types_id']);
            $this->asset_type_array = $asset_type;
            $temp['asset'] = $asset_arr;
            $temp['logs_list'] = $this->get_log_list($assets_id);

            //add from and to date inputs for each log, the months it has entries
            //in (a month, when chosen, is the report's window), and its CSV
            foreach ($temp['logs_list'] as $k=>$log) {
                $temp['logs_list'][$k]['fromdate'] = $this->date_picker('From Date','fromdate',date("Y-m-1",strtotime('-1 month')));
                $temp['logs_list'][$k]['todate'] = $this->date_picker('To Date','todate');
                $temp['logs_list'][$k]['months'] = $this->log_months((int) $assets_id, (int) $log['asset_field_groups_id']);
                $temp['logs_list'][$k]['csv'] = ($this->internal_links['assetcsv'] ?? ($this->base_url . '/assetcsv'))
                    . '/' . (int) $assets_id . '?log_id=' . (int) $log['asset_field_groups_id'];
            }

            $temp['useclass'] = __CLASS__;
            $temp['usemethod'] = 'gen_report';

            $wrap_temp['content'] = Templater::fill_template($this->module_path . '/assets/templates/content-assetreports.twig',
                null, $temp);

            return $this->get_admin_wrapper($wrap_temp, $asset_arr['asset_types_id'], $assets_id);

        } else {
            $this->core->set_message_error('That asset doesn\'t exist.');

            header('Location: ' . $this->internal_links['index']);
        }

        return '';
    }

    /* =========================================================================
     * ONE ASSET'S LOG AS A CSV (1.13.0)
     *
     * Beside each log's Generate Report on an asset's Reports page: the same
     * entries for the same window, as a spreadsheet, for month-end reports.
     * A Mileage Record's CSV also carries the miles each trip counts for, by
     * the same rule as Reports › Vehicles, so the two always agree.
     * ---------------------------------------------------------------------- */

    /** '2026-10' → ['2026-10-01', '2026-10-31']; anything else null. */
    public static function month_window(mixed $month): ?array
    {
        $month = (string) $month;
        if (!Mileage::is_month($month)) {
            return null;
        }
        $first = new \DateTimeImmutable($month . '-01');

        return [$first->format('Y-m-d'), $first->format('Y-m-t')];
    }

    /**
     * The months a log has entries in, newest first: '2026-10' => 'October 2026'.
     *
     * @return array<string,string>
     */
    private function log_months(int $assets_id, int $asset_field_groups_id): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT DISTINCT DATE_FORMAT(date_logged, '%Y-%m') AS ym FROM asset_log
              WHERE assets_id = :asset AND asset_field_groups_id = :log AND deleted < 1 AND date_logged IS NOT NULL
              ORDER BY ym DESC",
            ['asset' => $assets_id, 'log' => $asset_field_groups_id]
        ) ?: [] as $row) {
            if (Mileage::is_month((string) $row['ym'])) {
                $out[(string) $row['ym']] = (new \DateTimeImmutable($row['ym'] . '-01'))->format('F Y');
            }
        }

        return $out;
    }

    /** An answer as a spreadsheet wants it: Yes/No, Y-m-d, plain text. */
    private function csv_value(array $field, string $form_type): string
    {
        $column = $this->get_logger_storage_field_based_on_field_type($form_type);

        if ($column === 'boolean') {
            return (int) ($field['boolean'] ?? 0) > 0 ? 'Yes' : 'No';
        }
        if ($column === 'date_value') {
            $t = strtotime((string) ($field['date_value'] ?? ''));
            return $t ? date('Y-m-d', $t) : '';
        }
        $value = (string) ($field[$column] ?? '');

        return trim($column === 'long_text' ? Search::to_text($value) : $value);
    }

    /**
     * One log of one asset as CSV rows, oldest first: each field the log has
     * now, then when and by whom, then (for the Mileage Record) the miles.
     *
     * @return array{0:string,1:list<string>,2:list<array>} the file name, the header and the rows
     */
    public function log_csv(int $assets_id, int $asset_field_groups_id, ?string $from, ?string $to): array
    {
        $log   = $this->get_log($assets_id, $asset_field_groups_id, $from, $to, 0, null, 'ASC');
        $asset = $this->db->select('SELECT title FROM assets WHERE assets_id = :id', ['id' => $assets_id], true) ?: [];
        $miles = (new Mileage($this->db, $this->report_config('mileage')))->miles_by_submission($assets_id, $asset_field_groups_id);

        $headers = $log['headers'] ?? [];
        $header  = array_merge(array_values($headers), ['Logged', 'By'], $miles ? ['Miles counted', 'Why it did not count'] : []);

        $who = [];
        foreach ($log['entries'] ?? [] as $fields) {
            foreach ($fields as $field) {
                $who[(int) $field['user_id']] = '';
            }
        }
        [$in, $bind] = Reports\Fields::in(array_keys(array_filter($who, static fn($v, $id) => $id > 0, ARRAY_FILTER_USE_BOTH)), 'u');
        foreach ($in === '0' ? [] : ($this->db->select("SELECT user_id, user_first, user_last FROM users WHERE user_id IN ({$in})", $bind) ?: []) as $u) {
            $who[(int) $u['user_id']] = trim($u['user_first'] . ' ' . $u['user_last']);
        }

        $rows = [];
        foreach ($log['entries'] ?? [] as $submission => $fields) {
            $row  = [];
            $when = '';
            $by   = 0;
            foreach ($headers as $fid => $label) {
                $field = $fields[$fid] ?? null;
                $row[] = $field ? $this->csv_value($field, (string) ($log['fields'][$fid]['form_type'] ?? 'text')) : '';
            }
            foreach ($fields as $field) {
                $when = (string) $field['date_logged'];
                $by   = (int) $field['user_id'];
            }
            $row[] = $when !== '' ? date('Y-m-d H:i', strtotime($when)) : '';
            $row[] = $who[$by] ?? '';
            if ($miles) {
                $trip  = $miles[(string) $submission] ?? null;
                $row[] = $trip && $trip['problem'] === null ? $trip['miles'] : ($trip ? 0 : '');
                $row[] = $trip['problem'] ?? '';
            }
            $rows[] = $row;
        }

        $span = ($from && $to) ? date('Y-m-d', strtotime($from)) . '-to-' . date('Y-m-d', strtotime($to)) : 'all';
        if ($from && $to && date('Y-m-01', strtotime($from)) === date('Y-m-d', strtotime($from)) && date('Y-m-t', strtotime($from)) === date('Y-m-d', strtotime($to))) {
            $span = date('Y-m', strtotime($from));
        }
        $name = self::file_slug((string) ($asset['title'] ?? 'asset')) . '-' . self::file_slug((string) ($log['title'] ?? 'log')) . '-' . $span . '.csv';

        return [$name, $header, $rows];
    }

    /**
     * One log of one asset as a CSV: /m~/assetcsv/{assets_id}?log_id=2&month=2026-10
     * (or &fromdate=…&todate=…; nothing is the whole log). Sent and exited.
     */
    public function rout_assetcsv($get = [], $post = []): string
    {
        if (!$this->may_report()) {
            $this->core->set_message_error('You do not have permission to run reports.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        $asked = $this->log_export_request($get);
        if ($asked === null) {
            $this->core->set_message_error('That log doesn\'t exist.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }
        [$assets_id, $log_id, $from, $to] = $asked;

        [$name, $header, $rows] = $this->log_csv($assets_id, $log_id, $from, $to);
        $csv = Period::csv($header, $rows);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($csv));
        echo $csv;
        exit;
    }

    /**
     * What an export link asks for: an asset, one of its type's logs, and a
     * window (a month wins over dates; neither is the whole log). Null when
     * the log is not one of that asset's.
     *
     * @return array{0:int,1:int,2:?string,3:?string}|null
     */
    private function log_export_request(array $get): ?array
    {
        $assets_id = (int) ($get['id'] ?? $this->url_array[1] ?? 0);
        $log_id    = (int) ($this->get['log_id'] ?? 0);
        $group     = $log_id > 0 ? $this->db->select(
            'SELECT g.asset_field_groups_id FROM asset_field_groups g JOIN assets a ON a.asset_types_id = g.asset_types_id
              WHERE g.asset_field_groups_id = :log AND a.assets_id = :asset AND a.deleted = 0 AND COALESCE(g.deleted, 0) = 0',
            ['log' => $log_id, 'asset' => $assets_id],
            true
        ) : null;
        if (!$group) {
            return null;
        }

        $date = static function ($value): ?string {
            $t = strtotime(trim((string) $value));
            return $t ? date('Y-m-d', $t) : null;
        };
        $from = $date($this->get['fromdate'] ?? '');
        $to   = $date($this->get['todate'] ?? '');
        [$from, $to] = self::month_window($this->get['month'] ?? null) ?? [$from, $to];

        return [$assets_id, $log_id, $from, $to];
    }

    /**
     * One log of one asset as the PDF Generate Report makes, sent straight back
     * for a plain link: /m~/assetpdf/{assets_id}?log_id=2&month=2026-10. The
     * Vehicles report links each vehicle's month to it (1.13.0).
     */
    public function rout_assetpdf($get = [], $post = []): string
    {
        if (!$this->may_report()) {
            $this->core->set_message_error('You do not have permission to run reports.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        $asked = $this->log_export_request($get);
        if ($asked === null) {
            $this->core->set_message_error('That log doesn\'t exist.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }
        [$assets_id, $log_id, $from, $to] = $asked;

        $this->asset_array      = $this->get_asset($assets_id);
        $this->asset_type_array = $this->get_asset_type($this->asset_array['asset_types_id']);
        [$name] = $this->log_csv($assets_id, $log_id, $from, $to);
        $name   = preg_replace('/\.csv$/', '', $name);
        $path   = $this->make_pdf($this->log_report($assets_id, $log_id, $from, $to), $name . '-' . bin2hex(random_bytes(3)));
        $pdf    = (string) file_get_contents($path);
        @unlink($path);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $name . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }

    /* =========================================================================
     * REPORTS (1.12.0)
     *
     * Four views of everything the module holds, for Reports Managers and
     * admins: Inventory, Checkouts, Vehicles and Computers. The numbers come
     * from Reports\*, which read the database and config.php's 'reports' and
     * know nothing of pages; this builds each tab's view and its CSV. Filters
     * are a GET form, so a view is an address to bookmark or send.
     * ---------------------------------------------------------------------- */

    public const REPORT_TABS = [
        'inventory' => 'Inventory',
        'checkouts' => 'Checkouts',
        'vehicles'  => 'Vehicles',
        'computers' => 'Computers',
    ];

    private function may_report(): bool
    {
        return $this->signed_in() && ($this->is_reporter ?? false);
    }

    /** Every asset type there is, restricted or not: a reports manager sees them all. */
    private function report_types(): array
    {
        $out = [];
        foreach ($this->get_asset_types() ?: [] as $type) {
            if ((int) ($type['deleted'] ?? 0) === 0) {
                $out[(int) $type['asset_types_id']] = (string) $type['title'];
            }
        }

        return $out;
    }

    private function report_config(string $key): array
    {
        return (array) ($this->module_config['reports'][$key] ?? []);
    }

    private static function report_tab(mixed $tab): string
    {
        return isset(self::REPORT_TABS[(string) $tab]) ? (string) $tab : 'inventory';
    }

    /** The years the Checkouts and Vehicles tabs offer. */
    private function report_years(string $tab, \DateTimeImmutable $today): array
    {
        $earliest = $tab === 'vehicles'
            ? (new Mileage($this->db, $this->report_config('mileage')))->earliest()
            : (new CheckoutReport($this->db))->earliest();

        return Period::years($earliest, $today);
    }

    /** Reports: /m~/reports, /m~/reports/checkouts, /m~/reports/vehicles, /m~/reports/computers. */
    public function rout_reports($get = [], $post = []): string
    {
        if (!$this->may_report()) {
            $this->core->set_message_error('You do not have permission to see the Asset Manager reports.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        $tab     = self::report_tab($get['id'] ?? $this->url_array[1] ?? null);
        $today   = new \DateTimeImmutable('today');
        $content = Templater::fill_template(
            $this->module_path . '/assets/templates/content-reports-' . $tab . '.twig',
            null,
            $this->reports_view($tab, (array) $this->get, $today)
        );

        return $this->get_admin_wrapper(['content' => $content, 'tab' => 'reports']);
    }

    /**
     * What one tab draws, built apart from the route so a test can read it.
     * Each chart is handed over as data for ECharts and as a table.
     */
    public function reports_view(string $tab, array $src, \DateTimeImmutable $today): array
    {
        $tab   = self::report_tab($tab);
        $types = $this->report_types();
        $view  = [
            'tab'      => $tab,
            'tabs'     => [],
            'base'     => $this->internal_links['reports'] ?? ($this->base_url . '/reports'),
            'asset'    => $this->internal_links['asset'] ?? ($this->base_url . '/asset'),
            'types'    => $types,
        ];
        foreach (self::REPORT_TABS as $key => $label) {
            $view['tabs'][] = ['key' => $key, 'label' => $label, 'current' => $key === $tab,
                               'href' => $view['base'] . ($key === 'inventory' ? '' : '/' . $key)];
        }

        $inventory = new Inventory($this->db, $this->report_config('replacement'));
        $rows      = $inventory->rows($this->list_base(array_keys($types), ''));
        $query     = [];

        switch ($tab) {
            case 'inventory':
                $f = Inventory::filters($src, $rows);
                $view += ['f' => $f, 'locations' => Inventory::locations($rows), 'report' => $inventory->report(Inventory::apply($rows, $f), $today)];
                $query = array_filter(['type' => $f['type'] ?: null, 'location' => $f['location'] ?: null]);
                break;

            case 'checkouts':
                $years = $this->report_years('checkouts', $today);
                $fy    = Period::pick($src['fy'] ?? null, $years);
                $type  = (int) ($src['type'] ?? 0);
                $type  = isset($types[$type]) ? $type : 0;
                $view += ['f' => ['fy' => $fy, 'type' => $type], 'years' => $years, 'year_label' => Period::label($fy),
                          'report' => (new CheckoutReport($this->db))->report($fy, $type ? [$type] : array_keys($types)),
                          'assigned' => CheckoutReport::assigned($type ? array_filter($rows, static fn($r) => (int) $r['asset_types_id'] === $type) : $rows),
                          'months' => Period::MONTHS, 'elapsed' => Period::elapsed($fy, $today)];
                unset($view['report']['rows']);
                $query = array_filter(['fy' => $fy, 'type' => $type ?: null]);
                break;

            case 'vehicles':
                $years  = $this->report_years('vehicles', $today);
                $fy     = Period::pick($src['fy'] ?? null, $years);
                $months = Period::months($fy, $today);
                $month  = isset($months[(string) ($src['month'] ?? '')]) ? (string) $src['month'] : null;
                $report = (new Mileage($this->db, $this->report_config('mileage')))->report($fy, $month);
                unset($report['entries']);
                $query = array_filter(['fy' => $fy, 'month' => $month]);
                $csv   = ($this->internal_links['reportcsv'] ?? ($this->base_url . '/reportcsv')) . '/vehicles?' . http_build_query($query);
                //each vehicle's Mileage Record for the same window, as the PDF its own page makes
                [$fy_from, $fy_to] = Period::bounds($fy);
                $window = $month !== null ? ['month' => $month]
                        : ['fromdate' => substr($fy_from, 0, 10), 'todate' => date('Y-m-d', strtotime($fy_to . ' -1 day'))];
                foreach ($report['vehicles'] as $k => $v) {
                    $report['vehicles'][$k]['csv'] = $csv . '&vehicle=' . (int) $v['id'];
                    $report['vehicles'][$k]['pdf'] = !empty($report['form'])
                        ? ($this->internal_links['assetpdf'] ?? ($this->base_url . '/assetpdf')) . '/' . (int) $v['id'] . '?'
                          . http_build_query(['log_id' => (int) $report['form']] + $window)
                        : null;
                }
                $view += [
                    'f'           => ['fy' => $fy, 'month' => $month], 'years' => $years, 'year_label' => Period::label($fy),
                    'month_names' => $months, 'report' => $report, 'months' => Period::MONTHS, 'elapsed' => Period::elapsed($fy, $today),
                    //what the tiles and the vehicle table cover, and what they are compared with
                    'period'      => $month !== null ? $months[$month] : 'FY' . $fy,
                    'prior'       => $month !== null ? (new \DateTimeImmutable($month . '-01'))->modify('-1 year')->format('F Y') : 'FY' . ($fy - 1),
                ];
                break;

            case 'computers':
                $holders = [];
                foreach ($rows as $r) {
                    $holders[(int) $r['assets_id']] = Inventory::holder($r);
                }
                $view += ['f' => [], 'report' => (new Compliance($this->db, $this->report_config('compliance')))->report($today, $holders)];
                break;
        }

        $view['query'] = http_build_query($query);
        $view['csv']   = ($this->internal_links['reportcsv'] ?? ($this->base_url . '/reportcsv')) . '/' . $tab . ($query ? '?' . http_build_query($query) : '');
        //the sub-tabs and filters every tab opens with ({% include %} has nothing to resolve against)
        $view['head_html'] = Templater::fill_template($this->module_path . '/assets/templates/reports-head.twig', null, $view);

        return $view;
    }

    /**
     * A tab's CSV, for exactly the view its filters describe. Sent and exited.
     *
     * URL: {base}/reportcsv/{tab}?fy=2026
     */
    public function rout_reportcsv($get = [], $post = []): string
    {
        if (!$this->may_report()) {
            $this->core->set_message_error('You do not have permission to see the Asset Manager reports.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        [$filename, $csv] = $this->report_csv(self::report_tab($get['id'] ?? $this->url_array[1] ?? null), (array) $this->get, new \DateTimeImmutable('today'));

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($csv));
        echo $csv;
        exit;
    }

    /** A title as part of a file name: "Ford Fusion" → "ford-fusion". */
    public static function file_slug(string $title): string
    {
        return trim(substr(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)) ?? '', 0, 60), '-') ?: 'asset';
    }

    /** @return array{0:string,1:string} the file name and the CSV */
    public function report_csv(string $tab, array $src, \DateTimeImmutable $today): array
    {
        $types     = $this->report_types();
        $inventory = new Inventory($this->db, $this->report_config('replacement'));
        $rows      = $inventory->rows($this->list_base(array_keys($types), ''));
        $stamp     = $today->format('Y-m-d');

        switch (self::report_tab($tab)) {
            case 'checkouts':
                $fy   = Period::pick($src['fy'] ?? null, $this->report_years('checkouts', $today));
                $type = (int) ($src['type'] ?? 0);
                $type = isset($types[$type]) ? $type : 0;
                $bookings = (new CheckoutReport($this->db))->bookings($fy, $type ? [$type] : array_keys($types));

                return ["asset-checkouts-FY{$fy}-{$stamp}.csv", Period::csv(CheckoutReport::CSV, CheckoutReport::csv_rows($bookings))];

            case 'vehicles':
                $fy      = Period::pick($src['fy'] ?? null, $this->report_years('vehicles', $today));
                $months  = Period::months($fy, $today);
                $month   = isset($months[(string) ($src['month'] ?? '')]) ? (string) $src['month'] : null;
                $report  = (new Mileage($this->db, $this->report_config('mileage')))->report($fy, $month);
                $vehicle = (int) ($src['vehicle'] ?? 0);
                $titles  = array_column($report['vehicles'], 'title', 'id');
                $vehicle = isset($titles[$vehicle]) ? $vehicle : 0;
                $name    = 'vehicle-mileage-' . ($vehicle ? self::file_slug($titles[$vehicle]) . '-' : '') . ($month ?? 'FY' . $fy) . '-' . $stamp . '.csv';

                return [$name, Period::csv(Mileage::CSV, Mileage::csv_rows($report, $vehicle))];

            case 'computers':
                $holders = [];
                foreach ($rows as $r) {
                    $holders[(int) $r['assets_id']] = Inventory::holder($r);
                }
                $report = (new Compliance($this->db, $this->report_config('compliance')))->report($today, $holders);

                return ["computer-checkups-{$stamp}.csv", Period::csv(Compliance::csv_header($report), Compliance::csv_rows($report))];

            default:
                $f    = Inventory::filters($src, $rows);
                $list = Inventory::apply($rows, $f);

                return ["asset-inventory-{$stamp}.csv", Period::csv(Inventory::CSV,
                    $inventory->csv_rows($list, $this->key_details(array_column($list, 'assets_id')), $today))];
        }
    }

    public function rout_log()
    {

        $temp['is_admin'] = $this->is_admin ?? null;
        $temp['url'] = $this->base_url;
        $temp['active_asset_types'] = "tab-active";

        if (isset($this->url_array[1]) && isset($this->get['log_id'])) {
            $assets_id = $this->url_array[1];
            $asset_field_groups_id = $this->get['log_id'];
            $asset_arr = $this->get_asset($assets_id);
            $this->asset_array = $asset_arr;
            $temp['asset_type'] = $this->get_asset_type($asset_arr['asset_types_id']);
            $this->asset_type_array = $temp['asset_type'];
            $temp['asset'] = $asset_arr;

            //the shell (1.13.2): the search box OUTSIDE the target, and the list inside it
            $src  = (array) $this->get;
            $list = $this->log_list([]);
            $temp['log_search'] = $list->search_box(ListView::query($src), 'Search this log', ['assets_id' => (int) $assets_id, 'log_id' => (int) $asset_field_groups_id], 'Search this log');
            $temp['log_target'] = $list->target();
            $temp['log_table']  = $this->log_table($assets_id, $asset_field_groups_id, $src);

            $wrap_temp['content'] = Templater::fill_template($this->module_path . '/assets/templates/content-assetlogs.twig',
                null, $temp);

            return $this->get_admin_wrapper($wrap_temp, $asset_arr['asset_types_id'], $assets_id);


        } else {

            $this->core->set_message_error('That log doesn\'t exist.');

            header('Location: ' . $this->internal_links['index']);
        }

    }


    /*
     * Logger—logging form
     *
     * Individual forms for fields
     * */

    public function rout_logger()
    {

        $toolbar_type = $this->set_area_flag('logger');
        // hide intranet menu
        $this->core->config['hide_main_menu'] = true;
        $wrap_temp['content'] = '';

        //dump($this->session['inserted']);
        /*
         * we require at least:
         * 1. a field group id
         * 2. an asset id
         * */

        if (isset($this->get['asset_field_groups_id']) && isset($this->get['assets_id'])) {

            // if we are just coming to the page, or have just submitted the log and it failed
            if (!isset($this->session['log_submitted'])) {

                $asset_field_groups_id = $this->get['asset_field_groups_id'] ?? null;
                $assets_id = $this->get['assets_id'] ?? null;
                // for editing
                $asset_log_id = $this->get['asset_log_id'] ?? null;

                $wrap_temp['is_admin'] = $this->is_admin ?? null;
                $wrap_temp['form'] = $this->hidden('useclass', 'estuaries_modules\AssetManager', 'useclass');
                $wrap_temp['form'] .= $this->hidden('usemethod', 'save_log', 'usemethod');
                $wrap_temp['form'] .= $this->hidden('common[assets_id]', $assets_id, 'assets_id');
                $wrap_temp['form'] .= $this->hidden('common[user_id]', $this->session['user']['user_id'], 'assets_id');

                // if there is an $asset_log_id, we are editing
                if (isset($asset_log_id)) {
                    $wrap_temp['action'] = "edit";
                } else {
                    $wrap_temp['action'] = "add";
                }


                if (isset($assets_id)) {

                    // get the field group info
                    if ($group = $this->get_asset_type_field_groups(null, $asset_field_groups_id, 0)) {

                        //get all info and assets attached to this asset type
                        $asset = $this->get_asset($assets_id);
                        $this->asset_array = $asset;

                        //get all info and assets attached to this asset type
                        $this->asset_type_array = $this->get_asset_type($asset['asset_types_id']);

                        // get the form fields
                        $form = $this->create_asset_field_groups_form($asset_field_groups_id, null, $assets_id, 0, $asset_log_id);

                        //form title
                        $wrap_temp['title'] = $asset['title'];
                        //form title
                        $wrap_temp['subtitle'] = $group['title'];

                        //slap that content into a template
                        $wrap_temp['form'] .= $form;

                        // build form

                    } else {
                        $wrap_temp['message'] = "There is no form with that url.";
                    }

                } else {
                    $wrap_temp['message'] = "There is no asset to log against.";
                }

                //set button
                $wrap_temp['action_button'] = "<button type='submit' class='btn btn-primary'>Submit</button> <button onclick='window.close()' class='btn btn-default' >Cancel</button>";

            } else {

                // we have just successfully submitted the log

                // unset the session var
                unset($this->session['log_submitted']);

                // let them know
                $wrap_temp['message'] = "You have successfully submitted your log entry!";

                // ask them what they want to do now
                $wrap_temp['action_button'] = "<button type='button' onclick='history.back()' class='btn btn-primary'>Submit Another Entry</button> <button onclick='window.close()' class='btn btn-default' >Close</button>";

            }

            return $this->get_field_form_wrapper($wrap_temp);

        } else {
            if (!(isset($this->get['field_id']) || isset($this->get['asset_field_groups_id']))) {
                $this->core->set_message_error('There is no form for that.');
            } elseif (!isset($this->get['assets_id'])) {
                $this->core->set_message_error('You have not selected an asset to log against.');
            }
            header('Location: ' . $this->internal_links['index']);
        }
    }


    /* * * * * * * * * *
     *
     * WORKERS
     *
     * * * * * * * * * */

    /* templates */


    public function gen_report($get=[],$post=[])
    {
        if (!($this->signed_in() && ($this->is_reporter ?? false))) {
            return $this->refuse('run reports');
        }


        $temp['is_admin'] = $this->is_admin ?? null;
        $temp['url'] = $this->base_url;
        $temp['active_asset_types'] = "tab-active";
        //dump($post);

        if (isset($this->url_array[1]) && isset($this->get['log_id'])) {
            $assets_id = $this->url_array[1];
            $asset_field_groups_id = $this->get['log_id'];
            $asset_arr = $this->get_asset($assets_id);
            $this->asset_array = $asset_arr;
            $temp['asset_type'] = $this->get_asset_type($asset_arr['asset_types_id']);
            $this->asset_type_array = $temp['asset_type'];

            [$from, $to] = self::month_window($post['month'] ?? null) ?? [$post['fromdate'] ?? null, $post['todate'] ?? null];
            $content = $this->log_report($assets_id, $asset_field_groups_id, $from, $to);


            $pdf_location = $this->make_pdf($content,null);

            //open pdf
            $publocation = str_replace($this->core->app_root, '', $pdf_location) . '?rand=' . rand(1024, 2048);
            //dump($publocation);
            echo $publocation;
            die();


        } else {

            $this->core->set_message_error('That log doesn\'t exist.');

            header('Location: ' . $this->internal_links['index']);
        }

    }


    /**
     * @param $contents
     * @param $Bluesheets_id
     *
     * @return string
     */
    public function make_pdf($contents, $pdftitle=null): string
    {

        if (!is_dir($this->pdf_dir_root)) {
            mkdir($this->pdf_dir_root);
        }

        $pdftitle = $pdftitle ?? time();

        //pdf name
        $mypdf = $pdftitle . '.pdf';

        //full path to new pdf
        $mypdf_complete = $this->pdf_dir_root . '/' . $mypdf;
        // reference the Dompdf namespace
        //dump($this->core->all_css);

        // instantiate and use the dompdf class
        $dompdf = new Dompdf();
        $options = $dompdf->getOptions();
        $options->setDefaultFont('Helvetica');
        //$options->getDefaultFont();
        //dump($options->getDefaultFont());
        $dompdf->setOptions($options);

        //the report template is a whole document with its own styles (1.11.1)
        $dompdf->loadHtml(stripos($contents, '<html') !== false ? $contents : "<div class='row'>{$contents}</div>");
        //a log with many fields gets the page sideways rather than squeezed
        $dompdf->setPaper('letter', str_contains($contents, 'data-wide="1"') ? 'landscape' : 'portrait');
        sleep(1);

        // (Optional) Setup the paper size and orientation
        //$dompdf->setPaper('letter', 'portrait');

        // Render the HTML as PDF
        $dompdf->render();
        //page numbers, bottom right of every page
        $canvas = $dompdf->getCanvas();
        $font   = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text($canvas->get_width() - 100, $canvas->get_height() - 29, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 7, [0.29, 0.38, 0.42]);

        // Output the generated PDF to Browser
        //$dompdf->stream();
        //to get image headers locally

        // The next call will store the entire PDF as a string in $pdf
        $pdf = $dompdf->output();
        //dump($mypdf_complete);
        //  write $pdf to disk
        file_put_contents($mypdf_complete, $pdf);

        return $mypdf_complete;
    }



    /*
     * for live search
     * */
    public function ajax_nav_search($get,$post) :string
    {
        if (!$this->may_use()) {
            return $this->login_prompt();
        }

        $nav='';

        if(isset($post['asset_types_id'])) {

            $assets = $this->search_assets($post['asset_types_id'],$post['value'] ?? null,$post['is_active'],$post['start'],15);

            if(count($assets['assets']) > 0) {

                // get initial nav
                $navtemp['thisasset'] = (isset($post['assets_id']) && trim($post['assets_id'])>'') ? $this->get_asset($post['assets_id']):null;
                $navtemp['links'] = $this->internal_links;
                $navtemp['roles'] = $this->roles;
                $navtemp['assets'] = $assets['assets'];
                $navtemp['pagination'] = $assets['pagination'];
                $nav = Templater::fill_template($this->module_path . '/assets/templates/nav_asset_nav.twig', null, $navtemp);
            }
        }

        //dump($assets);

        return $nav;
    }

    public function ajax_search_assets($get,$post) {
        if (!$this->may_use()) {
            return $this->login_prompt();
        }


        //dump($post);
        return $this->search_assets_dressed($post['asset_types_id'],$post['value'] ?? null,$post['is_active'],$post['start'],$post['limit']);
    }

    public function search_assets_dressed($asset_types_id, $searchwords='', $is_active=1, $start=0, $limit=10) {

        $assets = $this->search_assets($asset_types_id,$searchwords,$is_active,$start,$limit);


        foreach ($assets['assets'] as $k=>$asset) {
            $assets['assets'][$k]['user'] = $this->userObj->get_user_link($asset['user_id']);
            //dump($asset);
            if(isset($asset['is_active'])) {
                if($is_active>0) {
                    $assets['assets'][$k]['is_active'] = $this->button_deactivate($asset['assets_id']);
                } else {
                    $assets['assets'][$k]['is_active'] = $this->button_activate($asset['assets_id']);
                }
                $assets['assets'][$k]['date_ordered'] = date("Y-m-d",strtotime($asset['date_ordered']));
            }
        }

        $assets['links'] = $this->internal_links;

        return Templater::fill_template($this->module_path . '/assets/templates/search-assets.twig', null, $assets);
    }

    public function search_assets($asset_types_id, $searchwords='', $is_active=1, $start=0, $limit=10):array
    {
        //interpolated into LIMIT below, and they arrive from the post
        $start = max(0, (int) $start);
        $limit = max(1, min(100, (int) $limit));

        // Two call sites pass NULL explicitly rather than relying on the ''
        // default (line 1542 hard-codes it; line 1563 forwards $post['value']
        // ?? null), so the parameter default never gets a chance to apply.
        // Normalize once here instead of guarding each use below.
        $searchwords = (string) ($searchwords ?? '');

        //dump([$start,$limit]);
        if (isset($asset_types_id)) {
            $valsarr = ['asset_types_id' => $asset_types_id, 'is_active' => $is_active];

            //$search was built as an ARRAY of fragments and then imploded over
            //the same variable, with the leading 'AND (' glued to the first
            //element and the ')' to the last. One flat OR list, so a second
            //typed word widened the list instead of narrowing it.
            [$clause, $clause_params] = Search::where(
                $searchwords,
                [
                    'title',
                    'al.text',
                    'al.long_text',
                    'al.date_logged',
                    'u.user_first',
                    'u.user_last',
                    "CONCAT_WS(' ', u.user_first, u.user_last)",
                ]
            );

            if ($clause !== '') {
                $search   = 'AND (' . $clause . ')';
                $valsarr += $clause_params;
            } else {
                $search = '';
            }


            //One asset per title and order date stands for its copies: the
            //lowest id in each, picked by MIN() so MySQL 8 accepts it under
            //ONLY_FULL_GROUP_BY (1.11.12). MariaDB returned whichever it read first.
            $searchquery = "
SELECT pick.*
FROM assets pick
WHERE pick.assets_id IN (
SELECT MIN(assets.assets_id)
FROM assets 
LEFT JOIN asset_log al on assets.assets_id = al.assets_id
LEFT JOIN users u on assets.user_id = u.user_id
WHERE (asset_types_id=:asset_types_id 
  AND assets.deleted < 1) $search AND is_active=:is_active GROUP BY assets.title, date_ordered
) ORDER BY pick.date_ordered DESC LIMIT $start,$limit
      ";

            $allquery = "
SELECT MIN(assets.assets_id) AS assets_id
FROM assets 
LEFT JOIN asset_log al on assets.assets_id = al.assets_id
LEFT JOIN users u on assets.user_id = u.user_id
WHERE (asset_types_id=:asset_types_id 
  AND assets.deleted < 1) $search AND is_active=:is_active GROUP BY assets.title, date_ordered ORDER BY assets.title, date_ordered DESC
      ";

            $return['assets'] = $this->db->select($searchquery, $valsarr);

            $total = $this->db->select($allquery, $valsarr, true);

            $total = count($total);
//dump([$total,$start,$limit]);
            $return['pagination'] = $this->build_pagination_nav($total,$start,$limit);

            return $return;

        }

        return ['assets'=>[],'pagination'=>''];
    }

    public function build_pagination_nav($total, $start=0, $limit=10): string
    {

        // no need for pagination
        if($total<=$limit) {
            return '';
        }

        $pages_count = ceil($total/$limit);
        //dump($pages_count);

        //start with wrapper
        $ret[] = '<div class="searchbox_pagination_wrap">';
        if($start==1) {
            $start=0;
        }
        if($start>0) {
            $ret[] = "<span class='searchbox_pagination' data-start='0' data-limit='$limit'><i class='fa fa-chevron-left'></i></span> ";
        }
        $n=0;
        do{
            $newstart = $n*$limit;
            $selected = ($start==$newstart) ? ' current':'';
            $page_label = $n+1;
            $ret[] = "<span class='searchbox_pagination$selected' data-start='$newstart' data-limit='$limit'>$page_label</span> ";
            $n++;
        } while($n<$pages_count);
        if($start<$newstart) {
            $endstart = ($start+$limit) +1;
            $ret[] = "<span class='searchbox_pagination' data-start='$endstart' data-limit='$limit'><i class='fa fa-chevron-right'></i></span> ";
        }
        $ret[] = '</div>';

        return implode("\n",$ret);
    }



    public function button_activate($assets_id, $classes = ''): string
    {

        return "<button class='activatebutton one_click btn btn-warning html_element_post onclick $classes' style='width: 100px; max-width:100%; margin-right:5px; cursor: pointer' data-assets_id=\"$assets_id\" data-targetdiv='#activatebutton$assets_id' data-useclass=\"" . __CLASS__ . "\" data-usemethod=\"ajax_set_is_active\" data-is_active='1' data-classes='$classes' title='Activate'><i class='fa fa-toggle-off'></i> Inactive</button> \n";
    }

    public function button_deactivate($assets_id, $classes = ''): string
    {

        return "<button class='activatebutton one_click btn btn-success html_element_post onclick $classes' style='width: 100px; max-width:100%; margin-right:5px; cursor: pointer' data-assets_id=\"$assets_id\" data-targetdiv='#activatebutton$assets_id' data-useclass=\"" . __CLASS__ . "\" data-usemethod=\"ajax_set_is_active\" data-is_active='0' data-classes='$classes' title='Deactivate'><i class='fa fa-toggle-on'></i> Active</button>\n";
    }

    public function ajax_set_is_active($get=[],$post=[]) {

        //It switched any asset on or off for anyone. The asset's own type decides.
        if (!$this->signed_in()) {
            return $this->refuse('change assets');
        }
        $type_id = $this->db->select('SELECT asset_types_id FROM assets WHERE assets_id = :id', ['id' => (int) ($post['assets_id'] ?? 0)], 1)['asset_types_id'] ?? null;
        if (!$this->may_administer_type($type_id)) {
            return $this->refuse('change assets of this type');
        }

        if(isset($post['is_active']) && isset($post['assets_id'])) {

            $is_active = $post['is_active'];
            $assets_id = $post['assets_id'];

            if($this->db->update("UPDATE assets SET is_active=:is_active WHERE assets_id=:assets_id",['is_active'=>$post['is_active'],'assets_id'=>$post['assets_id']])) {
                $return = ($is_active==1) ? $this->button_deactivate($assets_id):$this->button_activate($assets_id);
                return $return;
            }
        }
        return false;
    }


    public function create_logger_link(mixed $asset_field_groups_id, mixed $assets_id)
    {

        return $this->core->full_base_web_url . $this->internal_links['logger'] . "?asset_field_groups_id=$asset_field_groups_id&assets_id=$assets_id";
    }


    public function create_view_log_link(mixed $asset_field_groups_id, mixed $assets_id)
    {

        return $this->core->full_base_web_url . $this->internal_links['log'] . "/$assets_id/?log_id=$asset_field_groups_id";
    }


    public function create_report_log_link(mixed $asset_field_groups_id, mixed $assets_id)
    {

        //It returned a placeholder (https://www.starwars.com) and nothing used
        //it. Reports are made per asset, on its reports page (1.11.1).
        return $this->internal_links['assetreports'] . '/' . (int) $assets_id;
    }


    /* forms */


    /*
     * dress_asset_form()
     *
     * Creates asset base form elements and puts them with the appropriate key in the returning array
     * Fills inputs with optional values for an editing form.
     * */
    public function dress_asset_form($asset_type_array, $asset_values_array = [])
    {
        $asset_values_array['mdsg_accounts_id'] = (isset($asset_values_array['mdsg_accounts_id']) && $asset_values_array['mdsg_accounts_id'] > 0) ? $asset_values_array['mdsg_accounts_id'] : 2;

        $ret['assets_id'] = $this->hidden('common[assets_id]', $asset_values_array['assets_id'] ?? null, 'assets_id');
        $ret['asset_types_id'] = $this->hidden('common[asset_types_id]', $asset_values_array['asset_types_id'] ?? $asset_type_array['asset_types_id'], 'asset_types_id');
        $ret['Bluesheets_id'] = $this->Bluesheets_select('BlueSheet associated with this asset','table[assets][Bluesheets_id]',$asset_values_array['Bluesheets_id'] ?? null,'Bluesheets_id','Selecting a BlueSheet will auto-fill the title, description, account, and date ordered with those of the BlueSheet.');
        $ret['date_ordered'] = $this->date_picker('Date Ordered','table[assets][date_ordered]',$asset_values_array['date_ordered'] ?? null,'date_ordered');
        $ret['is_active'] = $this->checkbox_single('Is this asset currently active?', 'table[assets][is_active]', $asset_values_array['is_active'] ?? 1, 'is_active');
        $ret['title'] = $this->text('Title', 'table[assets][title]', $asset_values_array['title'] ?? null, 'title', 1);
        $ret['mdsg_accounts_id'] = $this->mdsg_accounts_id_drop('What account or grant paid for this asset?', 'table[assets][mdsg_accounts_id]', $asset_values_array['mdsg_accounts_id'] ?? 2, 'mdsg_accounts_id', 1, 'If you are unsure, leave the selection as-is.');
        $ret['asset_location'] = $this->select_drop('Where is this asset stored?','table[assets][asset_location]',$asset_type_array['asset_locations'],$asset_values_array['asset_location'] ?? null,'asset_location',1);
        $ret['description'] = $this->text_area('Description', 'table[assets][description]', $asset_values_array['description'] ?? null, 'description');
        $ret['image'] = $this->single_upload_with_preview('Image', 'table[assets][image]', $asset_values_array['image'] ?? null, 'image', 1);
        $ret['user_id'] = $this->user_drop('Owner', 'table[assets][user_id]', $asset_values_array['user_id'] ?? 0, 'user_id', verbiage: 'If this is permanently assigned to a user.');
        $ret['can_checkout'] = $this->checkbox_single('Is this individual asset available for checkout?', 'table[assets][can_checkout]', $asset_values_array['can_checkout'] ?? 0, 'can_checkout');
        $ret['requires_auth'] = $this->checkbox_single('Does checking this out require authorization from the asset manager?', 'table[assets][requires_auth]', $asset_values_array['requires_auth'] ?? 0, 'requires_auth');

        return $ret;

    }

    public function Bluesheets_select($label,$input_name='Bluesheets_id',$value=null,$id=null,$verbiage=null)
    {
        $bs_array = $this->db->select('SELECT Bluesheets_id, title, date_requested FROM Bluesheets ORDER BY date_requested DESC',[]);

        foreach ($bs_array as $row) {
            $bls[$row['Bluesheets_id']]="({$row['Bluesheets_id']}) {$row['title']} [{$row['date_requested']}]";
        }

        return $this->type_ahead_select($label,$input_name,$bls,$value,$id ?? $input_name,verbiage: $verbiage);
    }

    public function ajax_bluesheet_id_selected($get,$post): bool|string|null
    {
        //a whole BlueSheet row as JSON
        if (!$this->may_use()) {
            return null;
        }


        if(isset($post['Bluesheets_id'])) {

            if($bls = $this->db->select("SELECT * FROM Bluesheets WHERE Bluesheets_id=:Bluesheets_id",['Bluesheets_id'=>$post['Bluesheets_id']],1)) {
                return json_encode($bls);
            }
        }
        return null;
    }


    /**
     * @param array $wrap_temp
     * @return string
     */
    public function get_field_form_wrapper(array $wrap_temp): string
    {

        $temp = $wrap_temp;
        // minimalist page wrapper
        $this->core->config['use_min_page_wrap'] = true;

        return Templater::fill_template($this->module_path . '/assets/templates/stand_alone_form_wrapper.twig', null, $temp);
    }


    /*
     * save_log()
     *
     * @get $_GET
     * @post $_POST
     *
     * Expects multiple fields so each field is buried in the array
     * example
     * the [common] level are the common values shared between fields
     * * $post[common][assets_id]
     * * $post[common][user_id]
     *
     * The next level are the fields, themselves
     * inputs for the form_group id or 5 and field with the id of 1
     *  * $post[table][asset_log][5][1][text/date_logged/long_text] <--storage fields (text or date_logged or long_text) are determined by the fields
     *
     * inputs for the form_group id or 5 and field with the id of 2
     *  * $post[table][asset_log][5][2][text/date_logged/long_text] <--storage fields (text or date_logged or long_text) are determined by the fields
     * */
    public function save_log($get, $post)
    {
        if (!$this->may_use()) {
            return $this->login_prompt();
        }


        // these are the shared values and are required
        //
        // dump() used to be the else branch here, which var_dumps and DIES —
        // in production, on somebody's submission, with the whole $post printed
        // to the page. A malformed post is a broken form, not a reason to end
        // the request.
        if (!isset($post['common']) || !is_array($post['common'])) {
            $this->core->set_message_error(
                'That log entry could not be read — please open the form again and resubmit.'
            );

            return false;
        }

        $assets_id = (int) ($post['common']['assets_id'] ?? 0);
        //Whoever is signed in. The form posts common[user_id] as a hidden
        //field, and it used to be believed, so an entry could be logged in
        //anybody's name (1.11.6).
        $user_id   = $this->me();

        //The asset decides which forms may be logged against it: its type's
        //own field groups, and only on a type the caller can see. Without
        //this a featured group of ANY type could be posted against ANY asset,
        //and saving a featured group first deletes the asset's earlier
        //entries for it.
        $asset_row = $assets_id > 0
            ? $this->db->select('SELECT asset_types_id, deleted FROM assets WHERE assets_id = :id', ['id' => $assets_id], 1)
            : [];
        $asset_type_id = (int) ($asset_row['asset_types_id'] ?? 0);
        if ($asset_type_id < 1 || (int) ($asset_row['deleted'] ?? 0) > 0) {
            $this->core->set_message_error('That asset doesn\'t exist.');

            return false;
        }
        if (!isset($this->visible_types()[$asset_type_id]) && !$this->can_administer_type($asset_type_id)) {
            $this->core->set_message_error('That asset is not one you can see.');

            return false;
        }

        //Guarded because this method is posted to directly by the log form, not
        //only reached from save_asset() — and save_asset() is the ONLY caller
        //that checks. An absent key here used to be an undefined-key warning
        //followed by a foreach over null, and a warning printed into a response
        //body is its own bug.
        $groups = $post['table']['asset_log'] ?? null;

        if (!is_array($groups) || !$groups) {
            $this->core->set_message_error('There was nothing to log.');

            return false;
        }

        $written = 0;
        $failed  = 0;

        // the first level is the field group id
        foreach ($groups as $asset_field_groups_id => $fields) {

            if (!is_array($fields)) {
                continue;
            }

            //set an instance_id for this submission instance that binds these field values together in a single submission instance
            $submission_instance = $this->get_uuid();

            $asset_field_groups_id = (int) $asset_field_groups_id;
            $field_group = $asset_field_groups_id > 0 ? $this->get_asset_type_field_groups(null, $asset_field_groups_id) : [];

            //a group of this asset's type, or nothing of it is written — and
            //checked BEFORE a featured group deletes the earlier entries
            if (!is_array($field_group) || (int) ($field_group['asset_types_id'] ?? 0) !== $asset_type_id) {
                $failed += count($fields);
                continue;
            }
            //the fields that group is made of; anything else is not its answer
            $group_fields = array_map('intval', explode(',', (string) ($field_group['asset_type_field_ids'] ?? '')));

            if ((int) ($field_group['featured'] ?? 0) > 0) {
                // we are "deleting" prior entries
                $this->delete_field_group_log_entries($asset_field_groups_id, $assets_id);
            }

            // the second level is the field id
            foreach ($fields as $fid => $type_data_arr) {

                if (!is_array($type_data_arr)) {
                    continue;
                }

                $fid = (int) $fid;
                if (!in_array($fid, $group_fields, true)) {
                    $failed++;
                    continue;
                }

                foreach ($type_data_arr as $column_name => $data) {

                    //The key is the column the value is written to, so it is
                    //looked up, not trusted (LOG_VALUE_COLUMNS).
                    if (!in_array((string) $column_name, self::LOG_VALUE_COLUMNS, true)) {
                        $failed++;
                        continue;
                    }

                    //Built fresh per insert. It used to be assembled once per
                    //field and then blanked at the END of this loop, so a field
                    //posting a second column would have written a row carrying
                    //nothing but that column — no assets_id, and no
                    //submission_instance, which is NOT NULL with no default.
                    //Nothing posts two columns today; this stops it being one
                    //edit away.
                    $row = [
                        'asset_field_id'        => $fid,
                        'asset_field_groups_id' => $asset_field_groups_id,
                        'submission_instance'   => $submission_instance,
                        'assets_id'             => $assets_id,
                        'user_id'               => $user_id,
                        //always save the date logged
                        'date_logged'           => mysql_timestamp(),
                    ];

                    // now use the last key as the storage column for the data to save
                    $row[$column_name] = $this->log_value_for_column((string) $column_name, $data);

                    // we are always adding (featured or loggable)
                    if ($this->db->insert_form($row, 'asset_log')) {
                        $written++;
                    } else {
                        $failed++;
                    }
                }
            }
        }

        //Every insert is counted, not just the last one. $res used to be
        //reassigned per field and only the final value tested, so a submission
        //where four fields failed and the fifth succeeded reported "successfully
        //logged" — the worst possible answer, because the person stops looking.
        if ($failed > 0) {
            $this->core->set_message_error(
                $written > 0
                    ? "Only {$written} of " . ($written + $failed) . ' entries were saved. '
                      . 'Please check the log and re-enter anything missing.'
                    : 'There was a problem with your submission—please try again.'
            );

            return false;
        }

        if ($written === 0) {
            $this->core->set_message_error('There was nothing to log.');

            return false;
        }

        $this->core->set_message_success('The information has been successfully logged!');
        $this->session['log_submitted'] = true;

        //a details answer is part of what search reads; a log entry is not,
        //but rebuilding costs three queries and cannot be wrong
        $this->reindex_asset($assets_id);

        return true;
    }

    /**
     * One posted custom-field value, as the column it is bound for will take it.
     *
     * The storage column is chosen from the field's type by
     * get_logger_storage_field_based_on_field_type(), and the columns are not
     * all strings: `boolean` is int NOT NULL and `date_logged` is a timestamp.
     * An admin defines the fields, so what arrives here is only as well-formed
     * as the form they built.
     */
    private function log_value_for_column(string $column_name, mixed $data): mixed
    {

        //A field posting several values — the `checkboxes` type does, and it is
        //offered in the field editor — would otherwise reach varchar(255) as an
        //array. No such field exists yet, which is the only reason this has not
        //been seen.
        if (is_array($data)) {
            $data = implode(', ', array_filter(
                array_map(static fn($v): string => trim((string) $v), $data),
                static fn(string $v): bool => $v !== ''
            ));
        }

        return match ($column_name) {

            //A date_picker's answer, and nullable — "left blank" is a real
            //answer to an optional date field, and since 1.9 it is storable.
            //It gets its own column precisely so that null costs nothing: it
            //no longer has to double as the row's "when logged" stamp.
            //
            //strtotime() answers false for anything it cannot read, and false
            //is not null, so this must be tested rather than passed to
            //mysql_timestamp(), which would date() it into 1970-01-01.
            'date_value' => trim((string) $data) === '' || ($stamp = strtotime((string) $data)) === false
                ? null
                : mysql_timestamp($stamp),

            //Still guarded even though save_log() now sets this itself and no
            //field type maps here any more: $column_name comes off the POST, so
            //a form cached from before 1.9 can still post a date_logged key and
            //overwrite the stamp. Falling back to now keeps that honest — this
            //column has one meaning again and it is never null.
            'date_logged' => ($stamp = strtotime((string) $data)) === false
                ? mysql_timestamp()
                : mysql_timestamp($stamp),

            //int NOT NULL. An empty string reaching it fails the whole INSERT
            //under strict mode, and silently stores 0 on a server without it.
            'boolean' => (int) $data,

            default => $data,
        };
    }

    /*
     * Getters
     * methods that retrieve specific information
     * */


    /*
     * get_existing_field_group_log_values()
     *
     * Gets all entries of a field group, groups by submission instance id
     * Because a field group is made up of individual field entries, you have to lump the field entries together by their asset_field_groups_id
     * and submission_instance id—that makes up a single submission, mimicking a single row entry in a regular table.
     * */
    public function get_existing_field_group_log_values($asset_field_groups_id, $assets_id)
    {

        $result = $this->db->select('SELECT * FROM asset_log WHERE asset_log_id IN (SELECT MIN(asset_log_id) FROM asset_log WHERE asset_field_groups_id=:asset_field_groups_id AND assets_id=:assets_id GROUP BY submission_instance, date_logged) ORDER BY date_logged ', ['asset_field_groups_id' => $asset_field_groups_id, 'assets_id' => $assets_id]);

        return $result;
    }

    /*
     * asset types
     * */

    // asset type array
    public function get_asset_types($only_these_asset_types = [])
    {

        if(is_array($only_these_asset_types)) {
            foreach ($only_these_asset_types as $k=>$var) {
                $only_these_asset_types[$k] = intval($var);
            }
        }
        $only_these_asset_types = (is_array($only_these_asset_types)) ? implode(',', $only_these_asset_types) : null;
        //get asset types from database
        if ($only_these_asset_types > '') {
            $asset_types = $this->db->select("SELECT * FROM asset_types WHERE asset_types_id IN ($only_these_asset_types) ORDER BY title ", []);
        } else {
            $asset_types = $this->db->select("SELECT * FROM asset_types ORDER BY title ", []);
        }

        return $asset_types;

    }

    // asset type list
    public function get_asset_type_list($module_page_vars)
    {

        //get asset types from database
        $asset_types = $this->get_asset_types($module_page_vars);
        $return = [];
        foreach ($asset_types as $type) {

            $edit_button = '';
            $delete_button = '';

            //create buttons
            if($this->is_admin) {
                $edit_button = "<a class='btn btn-warning' href='{$this->internal_links['edittype']}/{$type['asset_types_id']}'><i class='fa fa-pencil'></i></a>";
                $delete_button = "<a class='btn btn-danger' href='{$this->internal_links['deletetype']}/{$type['asset_types_id']}'><i class='fa fa-trash'></i></a>";
            }
            $icon = ($type['fa_icon'] > '') ? "<i class='{$type['fa_icon']}' style='font-size: 1.2em'></i>" : '';

            $return[$type['asset_types_id']] = "<div class='row'><span class='col-1' style='text-align: center;padding-top: 8px;'>$icon</span><h2 class='col-7 '><a href='{$this->internal_links['type']}/{$type['asset_types_id']}'> {$type['title']}</a></h2><div class='col-4'>$edit_button $delete_button</div></div>";
        }

        return implode("\n", $return);
    }

    /*
     * get_asset_type()
     * gets asset type and it's fields
     *
     * @$asset_types_id
     * */
    public function get_asset_type($asset_types_id)
    {
        //get asset type data
        $asset_type = $this->db->select("SELECT * FROM asset_types WHERE asset_types_id=:asset_types_id", ['asset_types_id' => $asset_types_id], 1);


        //change asset_locations into array
        $asset_type['asset_locations'] = $this->convert_list_to_keyvalue_array($asset_type['asset_locations']);

        if($this->locker_integration) {
            $asset_type['locker_integration'] = $asset_type['locker_integration']>0;
        }

        //get asset type fields
        $asset_type['fields'] = $this->get_asset_type_fields($asset_types_id);

        //get asset type fields field groups
        $asset_type['field_groups'] = $this->get_asset_type_field_groups($asset_types_id);

        //get asset type fields field groups
        $asset_type['assets'] = $this->get_asset_list($asset_type,1);

        //get asset type fields field groups
        $asset_type['assets_notactive'] = $this->get_asset_list($asset_type,0);

        return $asset_type;
    }

    public function convert_list_to_keyvalue_array(mixed $list = '') {

        // turn into array
        $list = explode("\n",$list);

        $ret=[];
        // cycle through the array and make the key the same as the value
        foreach ($list as $val) {
            $val = str_replace("\r",'',$val);
            $ret[$val] = $val;
        }

        return $ret;
    }

    /*
     * get_asset_type_fields()
     * gets associates fields related to this asset type
     *
     * @$asset_types_id
     * */
    public function get_asset_type_fields($asset_types_id)
    {
        $fields = $this->db->select("SELECT af.*, COUNT(al.asset_log_id) as entries FROM asset_field af LEFT JOIN asset_log al on af.asset_field_id = al.asset_field_id WHERE asset_types_id=:asset_types_id GROUP BY af.asset_field_id", ['asset_types_id' => $asset_types_id]);

        $ret = [];
        // match the key to the field id
        foreach ($fields as $field) {
            $ret[$field['asset_field_id']] = $field;
        }

        return $ret;
    }

    /*
     * get_asset_type_field_groups()
     * gets associates field groups related to this asset type
     *
     * @$asset_types_id
     * */
    public function get_asset_type_field_groups($asset_types_id = null, $asset_field_groups_id = null, $featured = null)
    {
        if (isset($asset_types_id)) {
            //we are wanting to filter out featured or loggable. 0 is loggable and 1 is featured
            if (isset($featured)) {
                return $this->db->select("SELECT * FROM asset_field_groups WHERE asset_types_id=:asset_types_id AND featured=:featured", ['asset_types_id' => $asset_types_id, 'featured' => $featured]);
            } else {
//dump($asset_types_id);
                return $this->db->select("SELECT * FROM asset_field_groups WHERE asset_types_id=:asset_types_id ", ['asset_types_id' => $asset_types_id]);
            }
        } elseif (isset($asset_field_groups_id)) {

            return $this->db->select("SELECT * FROM asset_field_groups WHERE asset_field_groups_id=:asset_field_groups_id ", ['asset_field_groups_id' => $asset_field_groups_id], 1);
        }
    }


    /*
     * assets
     * */

    //asset
    public function get_asset($assets_id)
    {
        $asset = $this->db->select("SELECT assets.*,alt_checkout_form FROM assets LEFT JOIN asset_types a on assets.asset_types_id = a.asset_types_id WHERE assets_id=:assets_id", ['assets_id' => $assets_id], 1);

        if(isset($asset['alt_checkout_form']) && trim($asset['alt_checkout_form'])>'') {
            $asset['checkout_link'] = $asset['alt_checkout_form'];
        } else {
            $asset['checkout_link'] = $this->internal_links['assetcheckout'] . "/" . $asset['assets_id'];
        }
        $ret = $asset;
/*
        if (isset($ret['user_id']) && $ret['user_id'] == $this->session['user']['user_id']) {
            $ret['can_checkout'] = 1;
        }*/
        // get featured asset field groups
        $field_groups = (isset($ret['asset_types_id'])) ? $this->get_asset_type_field_groups($ret['asset_types_id'], null, 1) : null;

        if (isset($field_groups) && is_array($field_groups) && count($field_groups) > 0) {

            foreach ($field_groups as $group_arr) {

                $ret['extra_fields'][$group_arr['title']] = $this->get_log_featured($group_arr['asset_field_groups_id'], $assets_id);

            }
        }

        return $ret;
    }

    /*
     * get_asset_list()
     * gets list of assets for an asset type
     *
     * @$asset_types_id
     * */
    public function get_asset_list($asset_type,$is_active=1): array
    {
        $assets = $this->db->select("SELECT * FROM assets WHERE assets_id IN (SELECT MIN(assets_id) FROM assets WHERE asset_types_id=:asset_types_id AND is_active=:is_active GROUP BY title, date_ordered) ORDER BY title, date_ordered DESC ", ['asset_types_id' => $asset_type['asset_types_id'],'is_active'=>$is_active]);

        if (count($assets) > 0) {

            foreach ($assets as $asset) {

                // alt_checkout_form is a nullable column and is NULL for most
                // asset types; trim(null) is deprecated in PHP 8.1+. The
                // sibling check at get_asset_checkout_link() already guards
                // this — the guard was just never mirrored here.
                if(trim((string) ($asset_type['alt_checkout_form'] ?? ''))>'') {
                    $asset['checkout_link'] = $asset_type['alt_checkout_form'];
                } else {
                    $asset['checkout_link'] = $this->internal_links['assetcheckout'] . "/" . $asset['assets_id'];
                }
                $ret[$asset['assets_id']] = $asset;
            }

            return $ret;
        }
        return [];
    }

    public function save_asset($get = [], $post = [])
    {
        //The type that decides is the asset's own, when it exists: naming a type
        //you manage must not let you overwrite an asset of another.
        if (!$this->signed_in()) {
            return $this->refuse('save assets');
        }
        $existing = (int) ($post['common']['assets_id'] ?? 0);
        $type_id = $existing > 0
            ? ($this->db->select('SELECT asset_types_id FROM assets WHERE assets_id = :id', ['id' => $existing], 1)['asset_types_id'] ?? null)
            : ($post['common']['asset_types_id'] ?? null);
        if (!$this->may_administer_type($type_id)) {
            return $this->refuse('save assets of this type');
        }

        // gather common data
        //
        //The id the type check above was made against, never the posted
        //string: the check cast it and the update used to take it raw, so the
        //two could name different rows (1.11.6). An id that names no asset is
        //not an update of one.
        if ($existing > 0 && $type_id === null) {
            $this->core->set_message_error('That asset doesn\'t exist.');

            return false;
        }
        $assets_id = $existing > 0 ? $existing : null;

        //Moving an existing asset to another type needs that type too: being
        //its manager is permission over THIS type's assets, not a way to file
        //one under somebody else's.
        $posted_type = (int) ($post['common']['asset_types_id'] ?? 0);
        if ($assets_id !== null) {
            if ($posted_type > 0 && $posted_type !== (int) $type_id && !$this->may_administer_type($posted_type)) {
                return $this->refuse('move assets to that type');
            }
            $asset_types_id = $posted_type > 0 ? $posted_type : (int) $type_id;
        } else {
            $asset_types_id = $posted_type > 0 ? $posted_type : null;
        }

        // gather asset base data
        $assets['asset_types_id'] = $asset_types_id;
        $assets['Bluesheets_id'] = $post['table']['assets']['Bluesheets_id'] ?? null;
        $assets['date_ordered'] = $post['table']['assets']['date_ordered'] ?? null;
        $assets['title'] = $post['table']['assets']['title'] ?? null;
        $assets['mdsg_accounts_id'] = $post['table']['assets']['mdsg_accounts_id'] ?? null;
        $assets['image'] = $post['table']['assets']['image'] ?? null;
        $assets['user_id'] = $post['table']['assets']['user_id'] ?? null;
        $assets['asset_location'] = $post['table']['assets']['asset_location'] ?? null;
        $assets['description'] = $post['table']['assets']['description'] ?? null;
        $assets['is_active'] = $post['table']['assets']['is_active'] ?? 0;
        $assets['can_checkout'] = $post['table']['assets']['can_checkout'] ?? 0;
        $assets['requires_auth'] = $post['table']['assets']['requires_auth'] ?? 0;

        // now save asset info
        if (isset($assets_id)) {

            // this exists, so we are updating an asset
            if ($this->db->update_form($assets, 'assets', ['assets_id' => $assets_id])) {

                $this->core->set_message_success("The asset '" . self::esc($assets['title']) . "' has been successfully saved!");

                // gather featured log content
                if (isset($post['table']['asset_log']) && is_array($post['table']['asset_log']) && count($post['table']['asset_log']) > 0) {

                    $this->save_log($get, $post);
                }
                //record indefinite checkout for long-term user
                if($assets['user_id'] > '') {
                    // assign this to user
                    $this->assign_asset_to_user($assets_id, $assets['user_id']);
                } else {
                    //unassign this from any active assignments
                    $this->unassign_asset($assets_id);
                }

                //its name, description, owner and details are what search reads
                $this->reindex_asset((int) $assets_id);
                header("Location: {$this->internal_links['asset']}/$assets_id");
            } else {

                $this->core->set_message_error('There was a problem updating your asset. Please contact the webmaster.');
            }
        } else {

            // it's new, so we are creating an asset
            if ($assets_id = $this->db->insert_form($assets, 'assets')) {

                //needed for the featured log fields
                $post['common']['assets_id'] = $assets_id;

                $this->core->set_message_success("The asset '" . self::esc($assets['title']) . "' has been successfully saved!");

                //record indefinite checkout for long-term user
                if($assets['user_id'] > '') {
                    // assign this to user
                    $this->assign_asset_to_user($assets_id, $assets['user_id']);
                } else {
                    //unassign this from any active assignments
                    $this->unassign_asset($assets_id);
                }

                // gather featured log content
                if (isset($post['table']['asset_log']) && is_array($post['table']['asset_log']) && count($post['table']['asset_log']) > 0) {

                    $this->save_log($get, $post);
                }
                //its name, description, owner and details are what search reads
                $this->reindex_asset((int) $assets_id);
                header("Location: {$this->internal_links['asset']}/$assets_id");
            } else {

                $this->core->set_message_error('There was a problem creating your asset—please contact the webmaster.');
            }
        }

    }

    /*
     * assign assets (checkout)
     * */

    //asset checkout
    /**
     * @param $assetid
     * @param $forthisdatetime
     * @return mixed
     */
    public function get_asset_checkout_by_assetid_and_date($assetid, $forthisdatetime = null): mixed
    {
        $forthisdatetime = mysql_timestamp($forthisdatetime);

        $ret = $this->db->select('SELECT * FROM asset_checkout WHERE assets_id=:assetid AND ( ( `from_date` < :dt AND `to_date` > :dt ) || ( `from_date` < :dt AND `to_date` IS NULL ) ) AND  indefinite_lease<1', ['assetid' => $assetid, 'dt' => $forthisdatetime], 1);

        return $ret;
    }

    // asset checkout list

    /**
     * @param $assetid
     * @return array
     */
    public function get_asset_checkout_listOLD($assetid, $exclude_current = null, $start=0, $limit=10)
    {

        $no_current = '';
        if (isset($exclude_current)) {
            $no_current = 'AND to_date IS NOT NULL';
        }
        $count = $this->db->select("SELECT COUNT(DISTINCT asset_checkout_id) as count FROM asset_checkout WHERE assets_id=:assetid $no_current ORDER BY from_date DESC", ['assetid' => $assetid],1);

        $res = $this->db->select("SELECT * FROM asset_checkout WHERE assets_id=:assetid $no_current ORDER BY from_date DESC LIMIT $start,$limit", ['assetid' => $assetid]);

        $ret['pagination']['count'] = $count['count'];
        $ret['pagination']['start'] = $start;
        foreach ($res as $key => $co) {
            // format to and from dates
            $ret['rows'][$key]['from_date'] = date('Y-m-d g:ia', strtotime($co['from_date']));
            $ret['rows'][$key]['to_date'] = date('Y-m-d g:ia', strtotime($co['to_date']));
            $ret['rows'][$key]['checkout_reason'] = $co['checkout_reason'];

            // user links
            $ret['rows'][$key]['name'] = ($co['users_external_id'] > 0) ? $this->exuserObj->get_user_link($co['users_external_id']) : $this->userObj->get_user_link($co['user_id']);
        }
        return $ret;
    }

    public function get_my_checkout_list_ajax($get = [], $post = [])
    {
        if (!$this->may_use()) {
            return $this->login_prompt();
        }

        return $this->get_asset_checkout_list($post['asset_id'], $post['exclude_current'], $post['from'], $post['pagedisplaynum']);
    }

    // asset list
    public function get_asset_checkout_list($assetid, $exclude_current = null, $start=0, $limit=20): string
    {
        //interpolated into LIMIT below, and they arrive from the pager's post
        $start = max(0, (int) $start);
        $limit = max(1, min(100, (int) $limit));

        $no_current = '';
        if (isset($exclude_current)) {
            $no_current = 'AND to_date IS NOT NULL';
        }
        $count = $this->db->select("SELECT COUNT(DISTINCT asset_checkout_id) as count FROM asset_checkout WHERE assets_id=:assetid $no_current AND deleted<1 ORDER BY from_date DESC", ['assetid' => $assetid],1);

        $total_num = $count['count'];

        $results = $this->db->select("SELECT * FROM asset_checkout WHERE assets_id=:assetid $no_current AND deleted<1 ORDER BY from_date DESC LIMIT $start,$limit", ['assetid' => $assetid]);

        if (count($results) > 0) {
            //get comments
            //a path, not code: the module's templates are autoescaped by folder
            $template = $this->module_path . '/assets/templates/content-checkout-row.twig';
            foreach ($results as $row) {
                $row['date_range'] = $this->date_range_to_string($row['from_date'], $row['to_date']);

                $row['url'] = $this->base_url;
                $user_id = ($row['user_id'] == $row['submitter_user_id']) ? $row['submitter_user_id'] : $row['user_id'];
                $row['user'] = $this->userObj->get_user_link($user_id);


                $tmp[] = Templater::fill_template($template, null, $row);
            }
            //pager
            if (isset($total_num)) {
                //divide by page_display_num
                $divi = round($total_num / $limit);
                $pager[] = "<ul class='pager'>\n";
                for ($n = 1; $n <= $divi; $n++) {
                    $thisfrom = ($n - 1) * $limit;
                    $thisclass = ($thisfrom == $start) ? ' bold' : '';
                    $classname = __CLASS__;
                    $pager[] = "<li class='{$thisclass} html_element_post onclick' data-useclass='$classname' data-returndivid='checkout_history' data-usemethod='get_my_checkout_list_ajax' data-asset_id='$assetid' data-exclude_current='$exclude_current' data-from='{$thisfrom}' data-pagedisplaynum='{$limit}'>
                        {$n}</li>\n";
                }
                $pager[] = "</ul>\n";
                $tmp[] = implode('', $pager);
            }

            return implode("\n", $tmp);
        } else {
            return "<div class='col-sm-12' style='padding: 20px'>You have no reservations.</div>";
        }
    }


    /**
     * Assigns an asset to a specific user permanently
     *
     * Checks in the asset if currently checked out, then creates new checkout
     * record with infinite lease for specified user.
     *
     * @param int $asset_id The asset ID to assign
     * @param int $user_id The user ID to assign the asset to
     * @return bool True if assignment successful, false otherwise
     */
    public function assign_asset_to_user($asset_id, $user_id): ?bool
    {
        // Check if asset is currently checked out
        if ($current_checkout = $this->get_asset_checkout_by_assetid_and_date($asset_id)) {

            //if $user_id is the same as the current checkout user, then we do not need to do anything
            if($current_checkout['user_id'] == $user_id) {
                // make sure indefinite_lease is checked
                //This named :to_date and bound indefinite_lease, so PDO refused it
                //every time and the existing check-out never became an assignment.
                $this->db->update("UPDATE asset_checkout SET indefinite_lease = 1, to_date = NULL WHERE asset_checkout_id=:acid",
                    ['acid' => $current_checkout['asset_checkout_id']]);
                $this->reindex_asset((int) $asset_id);
                return true;
            }

            // Check the asset back in first
            $this->db->update("UPDATE asset_checkout SET to_date=:to_date WHERE asset_checkout_id=:acid",
                ['to_date' => mysql_timestamp(), 'acid' => $current_checkout['asset_checkout_id']]);
        }

        // Create new checkout with infinite lease
        return $this->checkout($asset_id, $user_id, 'Permanently assigned to user', null, mysql_timestamp(), indefinite: 1);
    }

    /**
     * Unassigns an asset from its permanently assigned user
     *
     * Finds any indefinite lease checkout records for the asset and checks them in
     * by setting the to_date to current timestamp.
     *
     * @param int $asset_id The asset ID to unassign
     * @return bool True if unassignment successful, false otherwise
     */
    public function unassign_asset($asset_id): ?bool
    {
        // Find indefinite lease checkout for this asset that is still active
        if ($checkout = $this->db->select(
            "SELECT asset_checkout_id FROM asset_checkout 
             WHERE assets_id = :asset_id 
             AND indefinite_lease = 1 
             AND to_date IS NULL",
            ['asset_id' => $asset_id],
            1
        )) {
            // Check the asset out for the current user
            return $this->db->update(
                "UPDATE asset_checkout 
                 SET to_date = :to_date 
                 WHERE asset_checkout_id = :acid",
                ['to_date' => mysql_timestamp(), 'acid' => $checkout['asset_checkout_id']]
            );
        }

        return false;
    }

    protected function date_range_to_string($from_date, $to_date): string
    {
        $zone = new \DateTimeZone($this->core->config['timezone']);

        //An indefinite assignment has NO to_date — that is what indefinite
        //means — and every permanent issue therefore reached DateTime(null).
        //On PHP 8.4 that is a deprecation printed mid-response, which on a host
        //with display_errors on lands inside an AJAX reply and can stop JSON
        //parsing. Saying "ongoing" is also the true answer.
        $fd = new \DateTime($from_date ?? 'now', $zone);

        if ($to_date === null || $to_date === '') {
            return $fd->format('m-d-Y, g:ia') . ' - ongoing';
        }

        $td = new \DateTime($to_date, $zone);
        $firstDate = $fd->format('Y-m-d');
        $secondDate = $td->format('Y-m-d');

        if ($firstDate == $secondDate) {
            return $fd->format('m-d-Y, g:ia') . '-' . $td->format('g:ia');
        } else {
            return $fd->format('m-d-Y, g:ia') . ' - ' . $td->format('m-d-Y, g:ia');
        }
    }

    /*
     * buttons and links
     * */

    /**
     * @param mixed $module_page_vars
     * @param $selected_type
     * @return string
     */
    private function create_asset_type_menu_icons(mixed $module_page_vars, $selected_type = 0): string
    {
        //get all asset types viewable on this page
        $all_assets = $this->get_asset_types($module_page_vars);
        $asset_menu[] = '<ul class="assess-types-menu">';
        $selected_id = '';
        foreach ($all_assets as $k => $asset) {
            $asset['asset_types_id'] = $asset['asset_types_id'] ?? null;
            $selected = ($selected_type == $asset['asset_types_id']) ? 'selected' : '';
            $asset_menu[] = "<li><a href='{$this->internal_links['type']}/{$asset['asset_types_id']}' alt='go to asset type, {$asset['title']}.' title='{$asset['title']}' class='$selected' data-toggle='tooltip' data-bs-original-title='{$asset['title']}'><i class='{$asset['fa_icon']}'></i></a></li> ";
        }
        $asset_menu[] = '</ul>';
        //dump(['menu'=>$asset_menu]);

        // create menu
        return implode("\n", $asset_menu);
    }

    private function asset_type_edit_button(mixed $asset_types_id, $extra_styles = '')
    {
        return "<a href='{$this->internal_links['edittype']}/$asset_types_id' class='btn btn-warning' style='$extra_styles'>
    <i class='fa fa-pencil'></i> Edit Type Description and Permissions</a>";
    }

    private function asset_type_admin_button(mixed $asset_types_id, $extra_styles = 'float:right')
    {
        return "<a href='{$this->internal_links['typeadmin']}/$asset_types_id' class='btn btn-warning' style='$extra_styles'>Go to Asset Type Admin</a>";
    }

    /**
     * @param mixed $assets_id
     * @param $extra_styles
     * @return string
     */
    private function asset_edit_button(mixed $assets_id, string $extra_styles = ''): string
    {
        return "<a href='{$this->internal_links['editasset']}/$assets_id' class='btn btn-warning' style='$extra_styles'>
    <i class='fa fa-pencil'></i> Edit Asset</a>";
    }

    /** Opens the add form pre-filled from this asset. Nothing is written until it is saved. */
    private function asset_duplicate_button(mixed $assets_id, string $extra_styles = ''): string
    {
        return "<a href='{$this->internal_links['duplicateasset']}/$assets_id' class='btn btn-secondary' style='$extra_styles'
    title='Start a new asset from a copy of this one'>
    <i class='fa fa-copy'></i> Duplicate</a>";
    }

    /**
     * @param mixed $assets_id
     * @param $extra_styles
     * @return string
     */
    private function asset_link_qrcode_download_button(string $title, string $description, string $link, string $tooltip_text): string
    {

        $QR = new \estuaries\QRCode($this->core, $this->get, $this->post);
        return $QR->create_QR_download_button($title, $description, $link, $tooltip_text, 'QR code');
    }

    /**
     * @param mixed $asset_field_id
     * @param $extra_styles
     * @return string
     */
    private function asset_field_edit_button(mixed $asset_field_id, $extra_styles = '')
    {
        return "<a href='{$this->internal_links['editfield']}/$asset_field_id' class='btn btn-warning' style='$extra_styles'>
    <i class='fa fa-pencil'></i> Edit Field</a>";
    }


    /* * * * * * * * * * * * * * * *
     * Setters
     * Methods that assign values
     * * * * * * * * * * * * * * * */

    /*  security  */

    /*
     * Sets the roles based on roles user has
     * */
    public function set_roles(array $user_roles, $manually_set_types_manager = false): void
    {
        /*
         * The `$user_roles = $user_roles ?? $this->core->session[...]` that
         * used to sit here was UNREACHABLE, and worse than unreachable: it
         * read like a guard. The parameter is typed `array`, so PHP rejects
         * null before this body runs, and an empty array is not null so ??
         * never yields the right-hand side. Callers guard at the call site
         * instead — see the constructor.
         */

        // matches up system role ids with module roles
        $rolestocheck = $this->module_config['roles'];

        //are you an admin?
        $this->is_admin = Authentication::is_allowed($user_roles, [1, 2, $rolestocheck['[Asset Manager] Admin']]);

        /*
         * An admin can do anything in this module, so the narrower roles are
         * implied rather than held separately. They used not to be: an
         * [Asset Manager] Admin who was not also a site admin failed the
         * reporter check, and so had no Reports link against any asset.
         * */

        //are you a reports' manager?
        $this->is_reporter = $this->is_admin
            || Authentication::is_allowed($user_roles, [1, 2, $rolestocheck['[Asset Manager] Reports Manager']]);

        //are you a type manager?
        // ?? never fired here — is_allowed() returns a bool, and false is not
        // null, so the manual override was dead. || is what was meant.
        $this->is_types_manager = $this->is_admin
            || Authentication::is_allowed($user_roles, [1, 2, $rolestocheck['[Asset Manager] Type Manager']])
            || $manually_set_types_manager;

        //are you a user?
        $this->is_user = $this->is_admin
            || Authentication::is_allowed($user_roles, [1, 2, $rolestocheck['[Asset Manager] User']]);

        if ($this->is_admin) {
            $this->roles['is_admin'] = true;
        }
        if ($this->is_reporter) {
            $this->roles['is_reporter'] = true;
        }
        if ($this->is_types_manager) {
            $this->roles['is_types_manager'] = true;
        }
        if ($this->is_user) {
            $this->roles['is_user'] = true;
        }
    }


    /**
     * determines if you are allowed to view the page
     * this is invoked
     */
    public function is_allowed(mixed $these_user_roles = null, array $my_user_roles = [], bool $render_index = true): bool|string
    {

        if ($these_user_roles == null) {
            return false;
        }

        // no roles to match against? only admin and superuser, please
        if (!$these_user_roles && Authentication::is_allowed($my_user_roles, [1, 2])) {
            if ($render_index) { //don't waste resources rendering the index, if we just want to see if they are authorized
                $this->core->set_message_error('You do not have permission to view that area.');

                return $this->rout_index();
            } else { //don't waste resources rendering the index, if we just want to see if they are authorized
                return true;
            }
        } else { //so see if we are allowed
            if (Authentication::is_allowed($my_user_roles, $these_user_roles)) {
                return true;
            } else {
                return false;
            }
        }
    }

    /**
     * May the current user administer this asset type — edit it, and build the
     * detail panels and logs that every asset of the type inherits?
     *
     * True for an [Asset Manager] Admin, who can do anything here; for an
     * [Asset Manager] Type Manager, which is what that role is named for and
     * previously gated nothing at all; and for whoever is named as the manager
     * of this particular type, so the person who looks after the vehicles can
     * maintain the vehicles without being given the run of everything.
     *
     * Pass the type id. Omitting it asks the broader question — may they
     * administer types in general — which is the right check before showing a
     * control that is not yet about one type.
     */
    private function can_administer_type($asset_types_id = null): bool
    {

        if ($this->is_admin || $this->is_types_manager) {
            return true;
        }

        if (!$asset_types_id) {
            return false;
        }

        //fall back to the type's own manager
        $asset_type = ($this->asset_type_array['asset_types_id'] ?? null) == $asset_types_id
            ? $this->asset_type_array
            : $this->get_asset_type($asset_types_id);

        $manager_id = $asset_type['user_id'] ?? null;

        return $manager_id > 0 && $manager_id == ($this->session['user']['user_id'] ?? null);
    }

    private function create_asset_type_menu(mixed $module_page_vars, $selected_type = 0)
    {
        //get all asset types
        $all_assets = $this->get_asset_types($module_page_vars);

        foreach ($all_assets as $k => $asset) {
            $asset_types[$asset['asset_types_id']] = $asset['title'];
        }
        //dump($asset_types);

        // create selectbox
        $select = $this->select_drop(options_array: $asset_types, selected_value: $selected_type, select_id: 'asset_type_menu', noselect_lable: 'Select an Asset Type to view.', extra_styles: 'max-width:300px;display:inline-block;');
        $select .= "\n<script>$(document).ready(function() {
          $(document).on('change','#asset_type_menu',function() {
            location.href = '{$this->internal_links['type']}/'+$('#asset_type_menu option:selected').val();
          })
        });</script>";

        return $select;
    }

    /*
     * Field Builder admin methods
     * Creation of individual fields for asset types to use in field forms
     * */

    public function ajax_field_form($get, $post)
    {
        if (!$this->may_administer_type($this->builder_type($post))) {
            return $this->refuse('change this asset type');
        }


        $selected = $post['form_type'] ?? null;
        // get available field input types
        $inputs = $this->_field_get_available_inputs(['_fieldinput_password'], []);

        foreach ($inputs as $classmethod => $fieldarr) {

            $selectarr[$classmethod] = $fieldarr['title'];
        }
        $temp['selectbox'] = $this->select_drop('Field Type', 'field_type_drop', $selectarr, $selected, 'field_type_drop');

        return Templater::fill_template($this->module_path . '/assets/templates/form-field_builder.twig', null, $temp);

    }

    public function ajax_field_form_selected($get, $post)
    {
        if (!$this->may_administer_type($this->builder_type($post))) {
            return $this->refuse('change this asset type');
        }


        $selected = $post['form_type'] ?? null;
        // get available field input types
        $inputs = $this->_field_get_available_inputs(['_fieldinput_password'], []);

        $temp = (isset($inputs[$selected])) ? $inputs[$selected] : ['title' => "There is no input with the name $selected"];
        $temp['targetdiv'] = $post['returndiv'] ?? '.fields';

        $temp['asset_types_id'] = $this->builder_type($post);
        $temp['_fieldinput_'] = $selected;


        return Templater::fill_template($this->module_path . '/assets/templates/form-builder_wrap.twig', null, $temp);

    }

    public function ajax_field_form_save($get, $post)
    {
        if (!$this->may_administer_type($this->builder_type($post))) {
            return $this->refuse('change this asset type');
        }


        $ins['asset_types_id'] = $post['asset_types_id'] ?? null;
        $ins['_fieldinput_'] = $post['_fieldinput_'] ?? null;
        $ins['form_label'] = $post['form_label'] ?? null;
        $ins['form_type'] = $post['form_type'] ?? null;
        $ins['form_options'] = $post['form_options'] ?? null;
        $ins['form_required'] = $post['form_required'] ?? 0;
        $ins['roles_allowed'] = $post['roles_allowed'] ?? null;
        $ins['is_loggable'] = $post['is_loggable'] ?? 0;

        // insert into db
        $this->db->insert('INSERT INTO asset_field(asset_types_id, _fieldinput_, form_label, form_type, form_options, form_required, roles_allowed, is_loggable) 
                            values(:asset_types_id, :_fieldinput_, :form_label, :form_type, :form_options, :form_required, :roles_allowed, :is_loggable) ', $ins);

        //Read by the section modal beneath (#am-field-created): it adds the
        //new field to the section being edited and refreshes the picker.
        //jQuery runs a script in markup it inserts.
        return '<script>if (typeof am_after_field_created === "function") { am_after_field_created(); }</script>';

    }

    /*
     * Finds any usage of the field to delete in the form groups, deletes thos
     * and then deletes the field
     * */
    public function ajax_field_deep_delete($asset_field_id)
    {
        //the field's own type decides, whatever the session says
        if (!$this->signed_in() || !$this->may_administer_type($this->field_type_id($asset_field_id))) {
            return $this->refuse('delete fields from this asset type');
        }


        // search for any form that has this field
        $forms = $this->db->select('SELECT * FROM asset_field_groups WHERE FIND_IN_SET(:asset_field_id,asset_type_field_ids) > 0 ', ['asset_field_id' => $asset_field_id]);

        // foreach of those forms, remove it from the field list and update the form
        foreach ($forms as $form) {

            // turn field ids into an array
            $farray = explode(',', $form['asset_type_field_ids']);

            // if in there, find the array key and delete it from the array, using that key
            if (($key = array_search($asset_field_id, $farray)) !== false) {
                unset($farray[$key]);
            }
            // update the form with the new fields
            $this->db->update('UPDATE asset_field_groups SET asset_type_field_ids=:fids WHERE asset_field_groups_id=:gid', ['fids' => implode(',', $farray), 'gid' => $form['asset_field_groups_id']]);
        }

        //remove the field from the table
        $this->db->delete('DELETE FROM asset_field WHERE asset_field_id=:fid', ['fid' => $asset_field_id]);
    }

    /*
     * Form Builder methods
     * admin methods for creation of forms made up of asset type fields
     *
     * */

    public function ajax_field_groups_form($get, $post)
    {
        if (!$this->may_administer_type($this->builder_type($post))) {
            return $this->refuse('change this asset type');
        }


        $selected = $post['form_type'] ?? null;
        // get available field input types
        $fields = $this->get_asset_type_fields($this->builder_type($post));
        foreach ($fields as $classmethod => $fieldarr) {

            $selectarr[$fieldarr['asset_field_id']] = $fieldarr['form_label'];
        }
        $selectarr["_"] = '------------';
        $selectarr["_create_field_"] = 'Create a new field…';
        $can_delete_fields = true;

        // if we are editing, front-load the existing data
        if (isset($post['asset_field_groups_id'])) {

            $old_form = $this->get_fg_form($post['asset_field_groups_id']);
            //It could not, because log_table() looked every saved answer's field
            //up among the section's CURRENT fields and failed on one taken
            //out. It looks such a field up on its own now (1.11.0).
            $can_delete_fields = true;
        } else {

            // else, instantiate the keys
            $old_form = [
                "asset_field_groups_id" => null,
                "title" => null,
                "asset_types_id" => $this->builder_type($post),
                "asset_type_field_ids" => null,
                "featured" => null,
                "is_loggable" => null
            ];
        }
        // load $old_form into $temp
        $temp = $old_form;
        $data_type = 1;

        // if there are extent fields, turn them into a list
        if ($temp['asset_type_field_ids'] > '') {
            $fields = explode(',', $temp['asset_type_field_ids']);

            foreach ($fields as $field_id) {
                $these_fields[] = $this->create_form_builder_list($field_id,$can_delete_fields);
            }

            //there are existing fileds—make sure we aren't including these fields in the selectbox because we can't use the same field twice in a form
            foreach ($selectarr as $fid=>$label) {
                if(!in_array($fid,$fields)) {
                    $newselectarr[$fid]=$label;
                }
            }

            $temp['asset_type_field_ids'] = implode('', $these_fields);

            if ($temp['featured'] > 0) {
                $data_type = 1;
            } else {
                $data_type = 2;
            }
            $selectarr = $newselectarr;
        }

        // load existing fields into selectbox
        $temp['selectbox'] = $this->select_drop('Fields', 'asset_type_fields', $selectarr, $selected, 'asset_type_fields', noselect_lable: 'Add a field to this section…');
        $temp['title'] = $this->text('Section name', 'title', $old_form['title'], 'entitled', 1);
        //1.11.0: the same words as the setup page — Details and Log
        $temp['data_type'] = $this->radiobuttons('What kind of section is this?', 'data_type', [1 => '<h5>Details</h5> Recorded once about each asset and kept current, and shown on its page: a serial number, a make and model.', 2 => '<h5>Log</h5> Recorded again and again, building a history: a trip\'s mileage, a checkup.'], $data_type, 'data_type');
        $temp['featured'] = $this->checkbox_single('Will the results be featured in the asset description?', 'featured', $old_form['featured'], 'featured');
        $temp['is_loggable'] = $this->checkbox_single('Will this be repeatedly entered, like a log?', 'is_loggable', $old_form['is_loggable'], 'is_loggable');

        return Templater::fill_template($this->module_path . '/assets/templates/form-form_builder.twig', null, $temp);

    }

    public function ajax_get_form_group_selectbox($get, $post)
    {
        //the type being built is the one in the session, as below
        if (!$this->may_administer_type($this->builder_type($post))) {
            return $this->refuse('change this asset type');
        }

        //an array of fields that are already used
        $post['exceptfields'] = $post['exceptfields'] ?? [];

        $fields = $this->get_asset_type_fields($this->builder_type($post));
        foreach ($fields as $classmethod => $fieldarr) {

            if(!in_array($fieldarr['asset_field_id'],$post['exceptfields'])) {
                $selectarr[$fieldarr['asset_field_id']] = $fieldarr['form_label'];
            }
        }
        $selectarr["_"] = '------------';
        $selectarr["_create_field_"] = 'Create a new field…';
        return $this->select_drop('Fields', 'asset_type_fields', $selectarr, null, 'asset_type_fields', noselect_lable: 'Add a field to this section…');
    }

    public function ajax_form_builder_add_newly_created_field($get, $post)
    {
        if (!$this->may_administer_type($this->builder_type($post))) {
            return $this->refuse('change this asset type');
        }

        // odds are, it's the latest field made
        $res = $this->db->select("SELECT asset_field_id FROM asset_field WHERE asset_types_id=:asset_types_id ORDER BY asset_field_id DESC LIMIT 1", ['asset_types_id' => $this->builder_type($post)], 1);
        return $this->create_form_builder_list($res,1);
    }

    public function ajax_form_builder_add_field($get, $post)
    {
        if (!$this->may_administer_type($this->builder_type($post))) {
            return $this->refuse('change this asset type');
        }


        return $this->create_form_builder_list($post['asset_field_id'],1);
    }

    public function ajax_form_builder_save($get, $post)
    {
        $type_id = $this->builder_type($post);
        if ($type_id === null || !$this->may_administer_type($type_id)) {
            return $this->refuse('change this asset type');
        }

        //The group is checked against the type the caller was just authorized
        //for. The id used to go to the UPDATE as posted, beside a separately
        //posted asset_types_id that was the only thing checked — so a manager
        //of one type could rewrite, or move into their own type, any other
        //type's forms (1.11.6).
        $group_id = (int) ($post['asset_field_groups_id'] ?? 0);
        $is_edit  = trim((string) ($post['asset_field_groups_id'] ?? '')) !== '';
        if ($is_edit) {
            $group = $group_id > 0
                ? $this->db->select('SELECT asset_types_id FROM asset_field_groups WHERE asset_field_groups_id = :id', ['id' => $group_id], 1)
                : [];
            if ((int) ($group['asset_types_id'] ?? 0) !== $type_id) {
                return $this->refuse('change that form');
            }
        }

        //ids, and only fields of this type, in the order the builder posted them
        $fields = null;
        if (isset($post['asset_type_field_ids']) && is_array($post['asset_type_field_ids'])) {
            $own = array_map('intval', array_column(
                $this->db->select('SELECT asset_field_id FROM asset_field WHERE asset_types_id = :t', ['t' => $type_id]) ?: [],
                'asset_field_id'
            ));
            $picked = [];
            foreach ($post['asset_type_field_ids'] as $fid) {
                $fid = (int) $fid;
                if ($fid > 0 && in_array($fid, $own, true) && !in_array($fid, $picked, true)) {
                    $picked[] = $fid;
                }
            }
            $fields = implode(',', $picked);
        }

        $ins['title'] = $post['title'] ?? null;
        $ins['asset_types_id'] = $type_id;
        $ins['asset_type_field_ids'] = $fields;

        $ins['featured'] = (($post['data_type'] ?? null) == 1) ? 1 : 0;
        $ins['is_loggable'] = (($post['data_type'] ?? null) == 2) ? 1 : 0;

        // insert into db
        // absent on an add — the empty string is what routes to insert_form()
        if (!$is_edit) {
            $this->db->insert_form($ins, 'asset_field_groups', 1);
        } else {
            $this->db->update_form($ins, 'asset_field_groups', ['asset_field_groups_id' => $group_id]);
        }

        //the setup page's sections, which the builder's form replaces (1.11.0)
        return $this->setup_sections($type_id);
    }

    public function create_form_builder_list($asset_field_id,$cantrash=true): string
    {

        $thisfield = $this->get_field($asset_field_id);

        $rand = 'randyid' . rand(50, 1050);

        if (is_array($asset_field_id)) {
            $asset_field_id = $asset_field_id['asset_field_id'];
        }
        //dump([$asset_field_id,$thisfield]);

        $trash = ($cantrash) ? "<div class='col'><i class='fa fa-trash deleteelement' data-divtodelete='#$rand'></i></div>":'<em class="col" style="color: #cccccc">Cannot delete from existing form.</em>';

        $this_field = "<div class='row field_list' id='$rand'>
<div class=' col'><input type='checkbox' name='asset_type_field_ids[]' value='$asset_field_id' checked='checked' style='opacity: 0'>{$thisfield['form_label']}</div>
$trash
</div> ";

        return $this_field;
    }

    /*
     * get_fg_form()
     * gets existing form entry
     *
     * @asset_field_groups_id - Integer
     * */
    private function get_fg_form(mixed $asset_field_groups_id): array
    {
        if ($field = $this->db->select("SELECT * FROM asset_field_groups WHERE asset_field_groups_id=:id AND deleted<1", ['id' => $asset_field_groups_id], 1)) {

            return $field;
        }
        return [];
    }

    /*
     * get_field()
     * gets existing field entry
     *
     * @asset_field_id - Integer
     * */
    private function get_field(mixed $asset_field_id): array
    {
        if ($field = $this->db->select("SELECT * FROM asset_field WHERE asset_field_id=:id", ['id' => $asset_field_id], 1)) {

            return $field;
        }
        return [];
    }

    /*
     * get_log()
     * gets existing log entry
     *
     * @asset_log_id - Integer
     * */
    private function get_log(mixed $assets_id, mixed $asset_field_groups_id, ?string $fromdate=null, ?string $todate=null, int $start_row=0, mixed $num_rows=null, string $dir='DESC') :array
    {
        // get field group info
        if($field_group = $this->get_field_group($asset_field_groups_id)) {

            // get the fields from asset_type_field_ids value above
            $fields = $this->db->select("SELECT * FROM asset_field WHERE asset_field_id IN({$field_group['asset_type_field_ids']}) AND deleted<1",[]);

            // cycle through the fields and set their key to be based off of asset_field_id
            foreach ($fields as $field) {
                $newfields[$field['asset_field_id']] = $field;
                $headers[$field['asset_field_id']] = $field['form_label'];
            }

            // attach to field group array
            $field_group['headers'] = $headers;
            $field_group['fields'] = $newfields;
            $field_group['entries'] = [];

            $limit = '';
            if(isset($num_rows)){
                // because we are dealing with DB entries that make a group submission, count how many fields (entries) per group
                // and times that by 4ht $num_rows to return
                $limit = 'LIMIT ' . $start_row . ',' . count($field_group['headers']) * $num_rows;
            }

            //Bound, not pasted in: these come from the report form. And the end
            //date runs to the end of that day — compared as midnight, anything
            //logged on the last day was left out of its own report.
            $datepart = '';
            $date_bind = [];
            $from_ts = isset($fromdate) ? strtotime((string) $fromdate) : false;
            $to_ts   = isset($todate) ? strtotime((string) $todate) : false;
            if ($from_ts !== false && $to_ts !== false) {
                $datepart = ' AND date_logged >= :from_day AND date_logged < :after_day';
                $date_bind = [
                    'from_day'  => date('Y-m-d 00:00:00', $from_ts),
                    'after_day' => date('Y-m-d 00:00:00', strtotime('+1 day', $to_ts)),
                ];
            }
            //dump($datepart);

            // get actual entries
            $entries = $this->db->select("SELECT * FROM asset_log WHERE assets_id=:assets_id AND asset_field_groups_id=:asset_field_groups_id{$datepart} AND deleted<1
 GROUP BY submission_instance,asset_log_id ORDER BY asset_log_id $dir $limit", ['assets_id' => $assets_id,'asset_field_groups_id' => $asset_field_groups_id] + $date_bind);
//dump($entries);
            foreach ($entries as $entry) {
                $formedentries[$entry['submission_instance']][$entry['asset_field_id']] = $entry;
            }

            if(count($entries)<1) {
                return $field_group;
            } else {
                $field_group['entries'] = $formedentries;

                return $field_group;
            }



        }
        return [];
    }

    /**
     * Render one custom field, or an empty string when it cannot be rendered.
     *
     * Empty rather than false, which is what the misses below used to return
     * against a `: string` signature. `declare(strict_types=0)` quietly coerced
     * that to '' and the caller concatenates it, so nothing broke — but the
     * signature was a lie, and turning strict types on anywhere in this file
     * would have made it a TypeError on a field whose form_type no longer has a
     * matching builder.
     */
    private function get_field_field(mixed $asset_field_id, mixed $asset_field_groups_id, mixed $value = null): string
    {
        if ($field = $this->get_field($asset_field_id)) {

            $field_to_save_to = $this->get_logger_storage_field_based_on_field_type($field['form_type']);

            if (is_array($field) && count($field) > 0) {
                $field['form_required'] = ($field['form_required'] == 0) ? null : $field['form_required'];
                //check if method exists
                if (method_exists($this, $field['form_type'])) {
                    $method = $field['form_type'];
                    if(in_array($method,['type_ahead_select', 'radiobuttons', 'checkboxes'])) {
                        //Initialized, because a field whose options are all
                        //blank leaves nothing to declare it and the undefined
                        //variable is then passed straight to the builder. An
                        //options list is admin-entered free text, so "somebody
                        //saved a box holding only newlines" is an ordinary
                        //Tuesday rather than a hypothetical.
                        $field_options = [];

                        $fo = explode("\n",$field['form_options']);
                        if(!is_array($fo)) {
                            $fo = explode("\r",$field['form_options']);
                        }
                        foreach ($fo as $option) {
                            if(trim($option)>'') {
                                $field_options[trim($option)] = trim($option);
                            }
                        }
                        $form = $this->$method($field['form_label'], 'table[asset_log][' . $asset_field_groups_id . '][' . $asset_field_id . ']['.$field_to_save_to.']', $field_options, $value, required: $field['form_required']);
                    } elseif ($method === 'date_picker' && trim((string) $value) === '') {
                        //Forms::date_picker() defaults a null value to NOW, so
                        //an unanswered optional date rendered as today and
                        //posted today — the field could not be left blank even
                        //though not one of them is required. nodate is the
                        //builder's own switch for "render this empty".
                        //
                        //Only when there is nothing to show: passing it
                        //unconditionally would blank a date already on file.
                        $form = $this->$method($field['form_label'], 'table[asset_log][' . $asset_field_groups_id . '][' . $asset_field_id . ']['.$field_to_save_to.']', $value, required: $field['form_required'], nodate: true);
                    } else {
                        $form = $this->$method($field['form_label'], 'table[asset_log][' . $asset_field_groups_id . '][' . $asset_field_id . ']['.$field_to_save_to.']', $value, required: $field['form_required']);
                    }
                    return $form;
                }
            }
        }
        return '';
    }

    /*
     * get_field_id_hidden_input() was removed here. It was private and had no
     * caller, and it built table[asset_log][{field}][asset_log_id] — TWO levels
     * where every live field name has three, group then field then column.
     * Wiring it back up would have fed save_log() a field id where it reads a
     * group id, and the string 'asset_log_id' where it reads a field id. Better
     * gone than waiting to be found and trusted.
     */

    private function get_asset_fields_dressed(mixed $asset_types_id)
    {

        $asset_type_arr = $this->get_asset_type($asset_types_id);
        //dump($asset_type_arr['fields']);

        $temp = $asset_type_arr;

        //slap that content into a template
        return Templater::fill_template($this->module_path . '/assets/templates/asset_fields_dressed.twig', null, $temp);
    }

    private function get_asset_checkout(int $asset_checkout_id)
    {
        return $this->db->select("SELECT 
    ac.*,
    ac.user_id as co_user_id,
    a.*,
    a.title as asset_title,
    a.description as asset_description,
    t.fa_icon,
    t.title as asset_type_title,
    t.description as asset_type_description,
    ur.user_email as asset_manager_email 
FROM asset_checkout ac LEFT JOIN assets a on ac.assets_id = a.assets_id LEFT JOIN asset_types t on a.asset_types_id = t.asset_types_id LEFT JOIN user_registry ur on t.user_id = ur.user_id WHERE asset_checkout_id=:asset_checkout_id ",['asset_checkout_id'=>$asset_checkout_id],1);
    }

    private function mdsg_accounts_id_drop(string $label, string $name, mixed $mdsg_accounts_id, string $id, int $required, string $verbiage = ''): string
    {

        $raw_accounts = $this->get_accounts();

        foreach ($raw_accounts as $account) {
            $accounts_for_form[$account['mdsg_accounts_id']] = $account['account_title'] . " ({$account['account_number']})";
        }

        return $this->type_ahead_select($label, $name, $accounts_for_form, [$mdsg_accounts_id], $id, $required, verbiage: $verbiage);
    }


    /**
     * @param null $mdsg_accounts_id
     * @param int $deleted
     *
     * @return array|mixed
     */
    public function get_accounts($mdsg_accounts_id = null, $deleted = 0): array
    {

        if (isset($account_numbers_id)) {
            $result = $this->db->select(
                'SELECT mdsg_accounts_id, account_number, account_title FROM mdsg_accounts WHERE mdsg_accounts_id = :mdsg_accounts_id AND deleted = :deleted',
                ['mdsg_accounts_id' => $mdsg_accounts_id, 'deleted' => $deleted],
                1
            );
        } else {
            $result = $this->db->select(
                'SELECT mdsg_accounts_id, account_number, account_title FROM mdsg_accounts WHERE deleted = :deleted ORDER BY account_number',
                ['deleted' => $deleted]
            );
        }

        return $result;
    }

    private function get_uuid()
    {
        return Uuid::uuid4()->toString();
    }

    private function create_asset_field_groups_form($asset_field_groups_id = null, mixed $afg_array = [], $assets_id = null, $where_featured_is = 1, $asset_type = [], $asset_log_id = null)
    {
        // if providing an $asset_field_groups_id, get the array by id
        if (isset($asset_field_groups_id)) {
            $afg_array = $this->get_asset_type_field_groups(null, $asset_field_groups_id);
            //dump($afg_array);
        }
        $fields = [];
        if (count($afg_array) > 0) {

            if (isset($afg_array[0])) {
                // we have a nested array of forms
                foreach ($afg_array as $k => $form) {

                    // make sure you only get the entries where 'featured' matches the $where_featured_is
                    if ($form['featured'] == $where_featured_is) {
                        $fields = $this->dress_indi_group_form($asset_field_groups_id, $afg_array, $assets_id, $form, $asset_log_id);
                    }
                }
            } else {

                //we have a single level form array
                $form = $afg_array;
                // make sure you only get the entries where 'featured' matches the $where_featured_is
                if ($form['featured'] == $where_featured_is) {

                    $fields = $this->dress_indi_group_form($asset_field_groups_id, $afg_array, $assets_id, $form, $asset_log_id);
                }
            }

            // wrap the fields in a field group


            return implode('', $fields);
        } else {

            return 'booty';
        }

    }

    private function dress_indi_group_form($asset_field_groups_id, $afg_array, $assets_id, $form, $asset_log_id)
    {

        $asset_field_groups_id = $asset_field_groups_id ?? $afg_array['asset_field_groups_id'];

        if (isset($asset_log_id)) {

            //get field values for the field group by asset_log_id
            $values = $this->db->select("SELECT * FROM asset_log WHERE asset_log_id=:asset_log_id AND deleted<1",
                ['asset_log_id' => $asset_log_id]);
        } elseif($afg_array['featured']>0) {
            //get field values for the field group, because there is only one instance allowed for featured form submissions
            $values = $this->db->select("SELECT * FROM asset_log WHERE asset_field_groups_id=:gid AND assets_id=:assets_id AND deleted<1",
                ['gid' => $asset_field_groups_id, 'assets_id' => $assets_id]);
        }

        $field_ids = explode(',', $form['asset_type_field_ids']);

        //Matched to their field by asset_field_id. They used to be matched by
        //POSITION — the n-th row to the n-th field — which holds only while the
        //SELECT happens to return rows in the group's field order. Insert a
        //field into the middle of a group and every value after it moves to
        //the wrong field, and saving that form writes them there.
        $by_field = [];
        foreach ((array) ($values ?? []) as $row) {
            if (is_array($row) && isset($row['asset_field_id'])) {
                $by_field[(string) $row['asset_field_id']] = $row;
            }
        }

        foreach ($field_ids as $id) {
            $value = $this->set_base_key_values_for_log_entry($by_field[trim((string) $id)] ?? []);

            // get the storage field to pull from based on the field form_type
            $field2use = $this->get_logger_storage_field_based_on_field_type($this->asset_type_array['fields'][$id]['form_type']);
            $existing_value = $value[$field2use];
            $fields[$id] = '<div>' . $this->get_field_field($id, $afg_array['asset_field_groups_id'], $existing_value). '</div>';
        }

        return $fields;
    }

    private function set_base_key_values_for_log_entry($existing_values = [])
    {

        $log['asset_log_id'] = $existing_values['asset_log_id'] ?? null;
        $log['assets_id'] = $existing_values['assets_id'] ?? null;
        $log['asset_field_id'] = $existing_values['asset_field_id'] ?? null;
        $log['asset_field_groups_id'] = $existing_values['asset_field_groups_id'] ?? null;
        $log['submission_instance'] = $existing_values['submission_instance'] ?? null;
        $log['user_id'] = $existing_values['user_id'] ?? null;
        $log['date_logged'] = $existing_values['date_logged'] ?? null;
        //Every storage column get_logger_storage_field_based_on_field_type()
        //can name has to be a key here — dress_indi_group_form() reads the one
        //it names straight off this array to pre-fill the field.
        $log['date_value'] = $existing_values['date_value'] ?? null;
        $log['boolean'] = $existing_values['boolean'] ?? null;
        $log['text'] = $existing_values['text'] ?? null;
        $log['long_text'] = $existing_values['long_text'] ?? null;
        $log['deleted'] = $existing_values['deleted'] ?? null;

        return $log;
    }

    private function delete_field_group_log_entries(int|string $asset_field_groups_id, int|string $assets_id)
    {
        if ($this->db->delete("DELETE FROM asset_log WHERE asset_field_groups_id=:fgid AND assets_id=:assets_id", ["fgid" => $asset_field_groups_id, "assets_id" => $assets_id])) {

            if ($this->db->optimize_table('asset_log')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A details section's answers for one asset, each with `value` as safe
     * HTML: text escaped, a date as a date, a checkbox as ✓ and the day it was
     * ticked — it showed a bare date, which read as an answer to a different
     * question (1.11.0).
     */
    private function get_log_featured(mixed $asset_type_field_ids, $assets_id)
    {
        $group = $this->get_field_group($asset_type_field_ids);
        $order = $group ? array_flip(self::section_field_ids($group)) : [];

        if($ret = $this->db->select('SELECT af.asset_field_id, af.form_label, af.form_type,al.text,al.long_text,al.date_logged,al.date_value,al.boolean FROM asset_log al LEFT JOIN asset_field af on al.asset_field_id = af.asset_field_id WHERE asset_field_groups_id=:flid AND assets_id=:asid AND COALESCE(al.deleted, 0) = 0', ['flid' => $asset_type_field_ids, 'asid' => $assets_id])) {
            $out = [];
            foreach ($ret as $field_entry) {
                //only fields the section still lists, in its order
                if ($order && !isset($order[$field_entry['asset_field_id']])) {
                    continue;
                }
                $col2use = $this->get_logger_storage_field_based_on_field_type($field_entry['form_type']);
                if ($col2use == 'boolean') {
                    $field_entry['value'] = ((int) $field_entry['boolean'] === 1)
                        ? '<span class="am-yes" aria-label="Yes">✓</span> <span class="am-when">' . date('M j, Y', strtotime((string) $field_entry['date_logged'])) . '</span>'
                        : '<span class="am-no">No</span>';
                } elseif ($col2use == 'date_value') {
                    $field_entry['value'] = ($field_entry['date_value'] ?? '') > ''
                        ? date('M j, Y', strtotime((string) $field_entry['date_value']))
                        : '<span class="am-no">—</span>';
                } else {
                    $v = trim((string) ($field_entry[$col2use] ?? ''));
                    //long_text is a WYSIWYG answer, HTML by design, as everywhere else
                    $field_entry['value'] = $v === '' ? '<span class="am-no">—</span>'
                        : ($col2use === 'long_text' ? SafeHtml::rich($v) : nl2br(htmlspecialchars($v, ENT_QUOTES)));
                }
                $out[$order[$field_entry['asset_field_id']] ?? 999 + count($out)] = $field_entry;
            }
            ksort($out);
            return array_values($out);
        }
        return [];
    }

    private function checked_out_by_who(array $asset_array = [], mixed $assets_id = null)
    {
        $asset = (count($asset_array) > 0) ? $asset_array : $this->get_asset($assets_id);

        $user_id_arr = $this->db->select('SELECT user_id, submitter_user_id, users_external_id, asset_checkout_id FROM asset_checkout WHERE assets_id=:assets_id AND (from_date < NOW() AND to_date IS NULL || from_date < NOW() AND to_date > NOW())', ['assets_id' => $asset['assets_id']], 1);

        if (count($user_id_arr) > 0) {
            return $user_id_arr;
        }
        return null;
    }

    /**
     * Why this person may not check this asset out now, or null if they may.
     *
     * One rule for the QR page that offers the form (rout_assetcheckout()) and
     * the handler that acts on it (save_checkin_out()). The handler used to
     * check none of it, so a post naming any asset checked it out — and for a
     * lockered asset, handed back the bay's PIN (1.11.6).
     */
    private function checkout_refusal(array $asset, array $type): ?string
    {
        $type_id = (int) ($asset['asset_types_id'] ?? 0);

        if (!isset($asset['assets_id']) || (int) ($asset['deleted'] ?? 0) > 0) {
            return "That asset doesn't exist.";
        }
        if (!isset($this->visible_types()[$type_id]) && !$this->can_administer_type($type_id)) {
            return 'That asset is not one you can see.';
        }

        $title = self::esc($asset['title'] ?? 'That asset');

        if ((int) ($asset['user_id'] ?? 0) > 0) {
            return "{$title} is assigned to somebody and is not available for checking out.";
        }
        if ((int) ($type['can_checkout'] ?? 0) !== 1 || (int) ($asset['can_checkout'] ?? 0) !== 1
            || (int) ($asset['is_active'] ?? 1) < 1) {
            return "{$title} is not available for checking out.";
        }

        //a type admin may do what its own settings would refuse anybody else
        if ($this->can_administer_type($type_id)) {
            return null;
        }

        //checkout_roles: none means anybody; otherwise one of them
        //(get_check_out_type() reads it the same way)
        $only = array_filter(array_map('intval', explode(',', (string) ($type['checkout_roles'] ?? ''))));
        if ($only && !array_intersect($only, array_map('intval', $this->session['user_roles'] ?? []))) {
            return "You are not one of the people who may check out {$title}.";
        }

        //AssetManager has no approval step of its own, so an asset that needs
        //the manager's say-so is not one to take off the shelf by QR code
        if ((int) ($asset['requires_auth'] ?? 0) > 0) {
            return "{$title} needs the asset manager's authorization before it is checked out. Please ask them.";
        }

        return null;
    }

    public function save_checkin_out($get, $post)
    {
        if (!$this->may_use()) {
            return $this->login_prompt();
        }


        //dump('WTH?!') was the fallback: a post without an asset printed debug
        //output and stopped the page.
        $assets_id = (int) ($post['assets_id'] ?? 0);
        if ($assets_id < 1) {
            $this->core->set_message_error('That check-out did not name an asset.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        /*
         * get all info and assets attached to this asset type
         * */
        $asset_arr = $this->get_asset($assets_id);
        $this->asset_array = $asset_arr;
        if (!isset($asset_arr['assets_id']) || !isset($post['confirm'])) {
            return '';
        }

        // get asset type array
        $asset_type = $this->get_asset_type($asset_arr['asset_types_id']);
        $this->asset_type_array = $asset_type;

        $me    = $this->me();
        $first = self::esc($this->session['user']['user_first'] ?? '');
        $title = self::esc($asset_arr['title'] ?? '');

        // we are checking out
        if (isset($post['checkout'])) {

            if (($why = $this->checkout_refusal($asset_arr, $asset_type)) !== null) {
                $this->core->set_message_error($why);

                return '';
            }

            if ($this->checkout($assets_id, $me, (string) ($post['checkout_reason'] ?? ''), (int) ($post['mdsg_accounts_id'] ?? 0) ?: null)) {

                $message = "Thank you {$first}, you have successfully checked out {$title}. Be sure to scan the QR code to check it back in before you return the item.";

                /*
                 * if using the locker module for physical locker integration...
                 *  - check if this asset is in a lockers_content
                 *  - if so, insert lockers_request
                 *  - retrieve PIN
                 *  - add it to message
                 */
                if ($this->locker_integration && $asset_type['locker_integration']) {

                    // an array will return if this asset is in a locker
                    if ($lockr = $this->locker?->checkout($me, $assets_id)) {
                        $message = "Thank you {$first}, you have successfully checked out {$title}." . $lockr['message'] . "<p>Do you wish to check it back in?</p>";
                    }
                }

                $this->core->set_message_success($message);
                $this->session['checkout_message'] = $message;

            } else {

                $this->core->set_message_error('We could not have you check out ' . $title . '.');
            }

        } elseif (isset($post['checkin'])) {

            //The check-out ended is one of THIS asset's, still open, and the
            //caller's own — or the caller administers the type. Any
            //asset_checkout_id used to be ended as posted, which is also how a
            //Checkout vehicle or room booking (same table) could be cut short
            //by anyone with the module's User role (1.11.6).
            $asset_checkout_id = (int) ($post['asset_checkout_id'] ?? 0);
            $row = $asset_checkout_id > 0
                ? $this->db->select(
                    'SELECT asset_checkout_id, user_id, indefinite_lease FROM asset_checkout
                      WHERE asset_checkout_id = :id AND assets_id = :assets_id AND deleted = 0
                        AND (to_date IS NULL OR to_date > NOW())',
                    ['id' => $asset_checkout_id, 'assets_id' => $assets_id],
                    1
                )
                : [];

            $is_type_admin = $this->can_administer_type($asset_arr['asset_types_id'] ?? null);
            $is_mine = isset($row['asset_checkout_id']) && (int) ($row['user_id'] ?? 0) === $me && $me > 0;

            if (!isset($row['asset_checkout_id'])
                || !($is_mine || $is_type_admin)
                //an assignment is ended by unassigning, from the asset's form
                || ((int) ($row['indefinite_lease'] ?? 0) > 0 && !$is_type_admin)) {
                $this->core->set_message_error('That is not a check-out you can return.');

                return '';
            }

            if ($this->checkin($asset_checkout_id)) {
                $message = "Thank you {$first}, you have successfully checked in {$title}.";

                $location = self::esc($asset_arr['asset_location'] ?? '');
                $this->session['checkedin'] = "<p>Thank you for checking in \"{$title}\". <br>Please be sure to return it to the storage location:</p><p>\"{$location}.\"</p>";

                $this->core->set_message_success($message);
            }
        }
        sleep(1);

        return '';
    }

    private function checkout(mixed $assets_id, mixed $user_id, string $reason, mixed $mdsg_accounts_id, mixed $from_date = null, mixed $to_date = null, int $indefinite = 0)
    {



        $from_date = $from_date ?? mysql_timestamp();
        // doublecheck it's not checked out
        if (!$this->is_checked_out($assets_id)) {
            $asset_checkout_id = $this->db->insert(
                "INSERT INTO asset_checkout(assets_id, submitter_user_id, user_id, from_date, to_date, checkout_reason, mdsg_accounts_id, indefinite_lease)
VALUES (:assets_id, :submitter_user_id, :user_id, :from_date, :to_date, :checkout_reason, :mdsg_accounts_id, :indefinite_lease)",
                [
                    'assets_id' => $assets_id,
                    'submitter_user_id' => $user_id,
                    'user_id' => $user_id,
                    'from_date' => $from_date,
                    'to_date' => $to_date,
                    'checkout_reason' => $reason,
                    'mdsg_accounts_id' => $mdsg_accounts_id,
                    'indefinite_lease' => $indefinite
                ], 1);

            $this->notify_manager_of_checkout($asset_checkout_id, $indefinite);
            $this->reindex_asset((int) $assets_id);

            return $asset_checkout_id;

        } else {
            //dump('it\'s checked out');
        }

    }

    private function checkin(mixed $asset_checkout_id)
    {
        //dump($asset_checkout_id);
        if ($res = $this->db->insert('UPDATE asset_checkout SET to_date=CURRENT_TIMESTAMP WHERE asset_checkout_id=:asset_checkout_id', ['asset_checkout_id' => $asset_checkout_id])) {

            $this->notify_manager_of_checkin($asset_checkout_id);
            $row = $this->db->select('SELECT assets_id FROM asset_checkout WHERE asset_checkout_id = :id', ['id' => $asset_checkout_id], 1);
            $this->reindex_asset((int) ($row['assets_id'] ?? 0));

            return $res;
        }
        return false;
    }

    private function is_checked_out(mixed $assets_id)
    {
        $res = $this->db->select('SELECT * FROM asset_checkout 
         WHERE assets_id=:assets_id 
           AND (
               to_date IS NULL
               OR 
               (from_date<NOW() AND to_date>NOW())
               )
               AND deleted=0', ['assets_id' => $assets_id]);

        if (count($res) > 0) {
            return $res;
        }
        return false;
    }


    /*
     * set_area_flag() used to be overridden here with a copy of the parent's
     * body, identical but for whitespace. It is gone: a duplicate that has to
     * be kept in step with the original is a bug waiting for the day somebody
     * fixes one of them. Inheriting it is also what gives this module its own
     * per-module area key rather than the shared one.
     */

    /** Static for the same reason field_plain_value() is. */
    private static function get_logger_storage_field_based_on_field_type(mixed $form_type)
    {

        switch ($form_type) {
            case 'checkbox_single':
                $field_to_save_to = 'boolean';
                break;
            case 'wysiwyg':
                $field_to_save_to = 'long_text';
                break;
            //date_value, not date_logged. Until 1.9 a date_picker's answer WAS
            //the row's own "when logged" stamp, so there was no way to say "no
            //date given" — a null would have erased the stamp to express it,
            //and every unanswered date field silently recorded today.
            case 'date_picker':
                $field_to_save_to = 'date_value';
                break;
            case 'type_ahead_select':
                $field_to_save_to = 'text';
                break;
            default:
                $field_to_save_to = 'text';
        }

        return $field_to_save_to;
    }

    private function get_field_group(mixed $asset_field_groups_id)
    {
        return $this->db->select("SELECT * FROM asset_field_groups WHERE asset_field_groups_id=:asset_field_groups_id",['asset_field_groups_id'=>$asset_field_groups_id],1);
    }

    /**
     * One log's list: its own fields, then when and by whom (1.13.2). Every
     * column sorts; the field columns are keyed f{asset_field_id}.
     */
    private function log_list(array $headers, int $per_page = 25): ListView
    {
        $columns = [];
        foreach ($headers as $fid => $label) {
            $columns['f' . (int) $fid] = (string) $label;
        }

        return new ListView(__CLASS__, 'ajax_log_table', self::LOG_TARGET,
            $columns + ['logged' => 'Logged', 'user' => 'Logged by'], 'logged', 'desc', $per_page, 'entries');
    }

    /** Redraw one log: the search box, the sort headers and the pager (1.13.2). */
    public function ajax_log_table($get, $post): string
    {
        if (!$this->may_use()) {
            return $this->login_prompt();
        }

        $assets_id = (int) ($post['assets_id'] ?? 0);
        $log_id    = (int) ($post['log_id'] ?? 0);
        $mine      = $log_id > 0 && $this->db->select(
            'SELECT g.asset_field_groups_id FROM asset_field_groups g JOIN assets a ON a.asset_types_id = g.asset_types_id
              WHERE g.asset_field_groups_id = :log AND a.assets_id = :asset AND a.deleted = 0 AND COALESCE(g.deleted, 0) = 0',
            ['log' => $log_id, 'asset' => $assets_id],
            true
        );

        return $mine ? $this->log_table($assets_id, $log_id, (array) $post) : "<p class='am-empty'>That log doesn't exist.</p>";
    }

    /**
     * One log's entries as the list fragment: searched, sorted and paged in
     * memory (a log is hundreds of entries, not thousands), so every column,
     * the log's own fields too, can sort. Rendered by rout_log() for the page
     * and ajax_log_table() for each live update.
     */
    public function log_table(mixed $assets_id, mixed $asset_field_groups_id, array $src = []): string
    {
        [$log_arr, $window, $list] = $this->log_window((int) $assets_id, (int) $asset_field_groups_id, $src);
        $carry = ['assets_id' => (int) $assets_id, 'log_id' => (int) $asset_field_groups_id];
        $state = $window['state'];

        //Export this list (1.13.3): every entry the search finds, in this order, not just this page
        $export = ($this->internal_links['logexport'] ?? ($this->base_url . '/logexport')) . '/' . (int) $assets_id . '?'
                . http_build_query(array_filter(['log_id' => (int) $asset_field_groups_id, 'q' => $state['q'], 'sort' => $state['sort'], 'dir' => $state['dir']],
                    static fn($v) => $v !== '' && $v !== null));

        return Templater::fill_template($this->module_path . '/assets/templates/content-log-table.twig', null, [
            'log'        => $log_arr,
            'headers'    => $log_arr['headers'] ?? [],
            'rows'       => $window['rows'],
            'list'       => $list->controls($state, $carry),
            'searched'   => Search::has_terms($state['q']),
            'export_csv' => $export . '&format=csv',
            'export_pdf' => $export . '&format=pdf',
        ]);
    }

    /**
     * One log's entries searched and sorted as $src asks, and the page it
     * asks for; with $per_page 0, every entry it finds, for an export.
     *
     * @return array{0:array,1:array{rows:array,state:array},2:ListView}
     */
    private function log_window(int $assets_id, int $asset_field_groups_id, array $src, int $per_page = 25): array
    {
        [$log_arr, $rows] = $this->log_entries($assets_id, $asset_field_groups_id);
        $headers = $log_arr['headers'] ?? [];
        $list    = $this->log_list($headers, $per_page > 0 ? $per_page : max(1, count($rows)));

        $sorts = [
            'logged' => static fn(array $r) => $r['logged'],
            'user'   => static fn(array $r) => $r['user_name'],
        ];
        foreach (array_keys($headers) as $fid) {
            $sorts['f' . (int) $fid] = static fn(array $r) => $r['sort'][$fid] ?? '';
        }

        $window = $list->window($rows, $src, static fn(array $r) => array_merge(array_values($r['text']), [$r['user_name'], $r['logged_label']]), $sorts, 'id');

        return [$log_arr, $window, $list];
    }

    /**
     * Export this list (1.13.3): one log's entries as the list shows them,
     * every one the search finds and in its order, as a CSV or a PDF.
     * /m~/logexport/{asset}?log_id=2&q=annapolis&sort=f21&dir=asc&format=pdf
     * Anyone who may see the list may take it away. Sent and exited.
     */
    public function rout_logexport($get = [], $post = []): string
    {
        if (!$this->may_use()) {
            $this->core->set_message_error('You do not have permission to see that log.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        $assets_id = (int) ($get['id'] ?? $this->url_array[1] ?? 0);
        $log_id    = (int) ($this->get['log_id'] ?? 0);
        $mine      = $log_id > 0 && $this->db->select(
            'SELECT g.asset_field_groups_id FROM asset_field_groups g JOIN assets a ON a.asset_types_id = g.asset_types_id
              WHERE g.asset_field_groups_id = :log AND a.assets_id = :asset AND a.deleted = 0 AND COALESCE(g.deleted, 0) = 0',
            ['log' => $log_id, 'asset' => $assets_id],
            true
        );
        if (!$mine) {
            $this->core->set_message_error('That log doesn\'t exist.');
            header('Location: ' . $this->internal_links['index']);
            return '';
        }

        [$name, $mime, $body] = $this->log_export($assets_id, $log_id, (array) $this->get, ($this->get['format'] ?? '') === 'pdf' ? 'pdf' : 'csv');

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . ($mime === 'application/pdf' ? 'inline' : 'attachment') . '; filename="' . $name . '"');
        header('Content-Length: ' . strlen($body));
        echo $body;
        exit;
    }

    /** @return array{0:string,1:string,2:string} the file name, its type and its bytes */
    public function log_export(int $assets_id, int $log_id, array $src, string $format): array
    {
        [$log_arr, $window, $list] = $this->log_window($assets_id, $log_id, $src, 0);
        $headers = $log_arr['headers'] ?? [];
        $state   = $window['state'];
        $miles   = (new Mileage($this->db, $this->report_config('mileage')))->miles_by_submission($assets_id, $log_id);
        $asset   = $this->db->select('SELECT title, asset_types_id FROM assets WHERE assets_id = :id', ['id' => $assets_id], true) ?: [];

        $header = array_merge(array_values($headers), ['Logged', 'Logged by'], $miles ? ['Miles counted', 'Why it did not count'] : []);
        $rows   = [];
        foreach ($window['rows'] as $r) {
            $row = [];
            foreach (array_keys($headers) as $fid) {
                $row[] = $r['text'][$fid] ?? '';
            }
            $row[] = $r['logged'] !== '' ? date('Y-m-d H:i', strtotime($r['logged'])) : '';
            $row[] = $r['user_name'];
            if ($miles) {
                $trip  = $miles[$r['submission']] ?? null;
                $row[] = $trip && $trip['problem'] === null ? $trip['miles'] : ($trip ? 0 : '');
                $row[] = $trip['problem'] ?? '';
            }
            $rows[] = $row;
        }

        //what the list was: its search and its order, in words, for the file and the PDF
        $columns = array_map('strval', $headers);
        $sorted  = $state['sort'] === 'logged' ? 'Logged' : ($state['sort'] === 'user' ? 'Logged by' : ($columns[(int) substr($state['sort'], 1)] ?? 'Logged'));
        $order   = $sorted . ', ' . ($state['dir'] === 'desc' ? 'high to low' : 'low to high');
        if ($state['sort'] === 'logged') {
            $order = 'Logged, ' . ($state['dir'] === 'desc' ? 'newest first' : 'oldest first');
        }
        $what = (Search::has_terms($state['q']) ? 'Search “' . $state['q'] . '” · ' : 'Every entry · ') . 'sorted by ' . $order;

        $base = self::file_slug((string) ($asset['title'] ?? 'asset')) . '-' . self::file_slug((string) ($log_arr['title'] ?? 'log'))
              . (Search::has_terms($state['q']) ? '-' . self::file_slug($state['q']) : '') . '-' . date('Y-m-d');

        if ($format !== 'pdf') {
            return [$base . '.csv', 'text/csv; charset=UTF-8', Period::csv($header, $rows)];
        }

        $esc  = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $html = Templater::fill_template($this->module_path . '/assets/templates/content-log-report.twig', null, [
            'asset'       => ['title' => (string) ($asset['title'] ?? '')],
            'type'        => (string) ($this->get_asset_type((int) ($asset['asset_types_id'] ?? 0))['title'] ?? ''),
            'log_title'   => (string) ($log_arr['title'] ?? 'Log'),
            'details'     => [],
            'headers'     => $header,
            'rows'        => array_map(static fn(array $row) => array_map(static fn($v) => $v === '' ? '<span class="none">—</span>' : $esc($v), $row), $rows),
            'site_name'   => $this->site_name(),
            'range'       => $what,
            'range_label' => 'This list',
            'generated'   => date('M j, Y g:ia'),
            'by'          => trim(($this->session['user']['user_first'] ?? '') . ' ' . ($this->session['user']['user_last'] ?? '')),
            'wide'        => count($header) > 6,
        ]);
        $path = $this->make_pdf($html, $base . '-' . bin2hex(random_bytes(3)));
        $pdf  = (string) file_get_contents($path);
        @unlink($path);

        return [$base . '.pdf', 'application/pdf', $pdf];
    }

    /**
     * Every entry of one log, one row per submission: each field's answer as
     * markup for the cell (escaped, or an editor's HTML sanitized), as plain
     * text for the search, and as a value to sort by (a number sorts as one).
     *
     * @return array{0:array,1:list<array>} the log (title, headers, fields) and its rows
     */
    private function log_entries(int $assets_id, int $asset_field_groups_id): array
    {
        $log_arr = $this->get_log($assets_id, $asset_field_groups_id, null, null, 0, null, 'DESC');
        $headers = $log_arr['headers'] ?? [];
        $dash    = '<span class="disabled">-</span>';

        $users = [];
        foreach ($log_arr['entries'] ?? [] as $fields) {
            foreach ($fields as $field) {
                $users[(int) $field['user_id']] = '';
            }
        }
        [$in, $bind] = Reports\Fields::in(array_filter(array_keys($users)), 'u');
        foreach ($in === '0' ? [] : ($this->db->select("SELECT user_id, user_first, user_last FROM users WHERE user_id IN ({$in})", $bind) ?: []) as $u) {
            $users[(int) $u['user_id']] = trim($u['user_first'] . ' ' . $u['user_last']);
        }

        $rows = [];
        foreach ($log_arr['entries'] ?? [] as $fields) {
            $row = ['id' => PHP_INT_MAX, 'cells' => [], 'text' => [], 'sort' => [], 'logged' => '', 'user_id' => 0, 'submission' => ''];

            foreach ($fields as $fid => $field) {
                $row['submission'] = (string) $field['submission_instance'];
                //a field taken out of the section since (1.11.0) is looked up on its own
                $type   = $log_arr['fields'][$fid]['form_type'] ?? ($this->get_field($fid)['form_type'] ?? 'text');
                $column = $this->get_logger_storage_field_based_on_field_type($type);
                $plain  = $this->csv_value($field, (string) $type);

                if ($column === 'boolean') {
                    $cell  = (int) $field['boolean'] > 0 ? '<i class="fa fa-check-square" aria-hidden="true"></i><span class="screen-reader">Yes</span>' : $dash;
                    $plain = (int) $field['boolean'] > 0 ? 'Yes' : '';
                } elseif ($column === 'date_value') {
                    $cell = $plain !== '' ? htmlspecialchars($plain, ENT_QUOTES) : $dash;
                } elseif ($column === 'long_text') {
                    $cell = trim((string) ($field['long_text'] ?? '')) !== '' ? SafeHtml::rich((string) $field['long_text']) : $dash;
                } else {
                    $cell = $plain !== '' ? htmlspecialchars($plain, ENT_QUOTES) : $dash;
                }

                $number = str_replace([',', '$', ' '], '', $plain);
                $row['cells'][$fid] = $cell;
                $row['text'][$fid]  = $plain;
                $row['sort'][$fid]  = is_numeric($number) ? (float) $number : mb_strtolower($plain);
                $row['id']          = min($row['id'], (int) $field['asset_log_id']);
                $row['logged']      = (string) $field['date_logged'];
                $row['user_id']     = (int) $field['user_id'];
            }

            //the section's CURRENT fields, in order; a field added since shows a dash
            foreach (array_keys($headers) as $fid) {
                $row['cells'][$fid] ??= $dash;
                $row['text'][$fid]  ??= '';
                $row['sort'][$fid]  ??= '';
            }

            $row['logged_label'] = $row['logged'] !== '' ? date('M j, Y g:ia', strtotime($row['logged'])) : '';
            $row['user_name']    = $users[$row['user_id']] ?? '';
            $row['user_html']    = $row['user_id'] > 0 ? $this->userObj->get_user_link($row['user_id']) : $dash;
            $rows[] = $row;
        }

        return [$log_arr, $rows];
    }

    /**
     * One log's entries for a date range, as the HTML the PDF is drawn from
     * (1.11.1). Every value is escaped here: the template prints cells raw so
     * a ticked box can carry its ✓, and the text people typed must not.
     */
    public function log_report(mixed $assets_id, mixed $asset_field_groups_id, ?string $fromdate=null, ?string $todate=null, int $start_row=0, mixed $num_rows=null, string $dir='DESC')
    {
        $log_arr = $this->get_log($assets_id, $asset_field_groups_id, $fromdate, $todate, $start_row, $num_rows, 'ASC');
        $asset_arr = (count($this->asset_array)>0) ? $this->asset_array:$this->get_asset($assets_id);
        $this->asset_array = $asset_arr;
        $esc = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $dash = '<span class="none">—</span>';

        //the asset's details, as plain label and value
        $details = [];
        foreach ($asset_arr['extra_fields'] ?? [] as $entries) {
            foreach ($entries as $entry) {
                $details[] = ['label' => $entry['form_label'], 'value' => trim(strip_tags(str_replace('</span> <span', '</span>  <span', (string) $entry['value'])))];
            }
        }

        $headers = $log_arr['headers'] ?? [];
        $names   = [];
        $rows    = [];

        foreach ($log_arr['entries'] ?? [] as $submission_id => $fields) {
            $cells = [];
            $when  = null;
            $who   = 0;
            foreach ($fields as $field) {
                //a field taken out of the section since (1.11.0) is looked up on its own
                $type = $log_arr['fields'][$field['asset_field_id']]['form_type']
                    ?? ($this->get_field($field['asset_field_id'])['form_type'] ?? 'text');
                $column = $this->get_logger_storage_field_based_on_field_type($type);

                if ($column === 'boolean') {
                    $cells[$field['asset_field_id']] = (int) $field['boolean'] > 0 ? '<span class="yes">✓</span>' : $dash;
                } elseif ($column === 'date_value') {
                    $cells[$field['asset_field_id']] = ($field['date_value'] ?? '') > '' ? $esc(date('M j, Y', strtotime((string) $field['date_value']))) : $dash;
                } else {
                    $v = trim((string) ($field[$column] ?? ''));
                    $cells[$field['asset_field_id']] = $v !== '' ? nl2br($esc($column === 'long_text' ? Search::to_text($v) : $v)) : $dash;
                }
                $when = $field['date_logged'];
                $who  = (int) $field['user_id'];
            }

            //the section's CURRENT fields, in order; a field added since shows a dash
            $row = [];
            foreach ($headers as $fid => $head) {
                $row[] = $cells[$fid] ?? $dash;
            }
            $row[] = $when ? $esc(date('M j, Y', strtotime((string) $when))) : $dash;

            if ($who > 0 && !isset($names[$who])) {
                $u = $this->userObj->get_user($who);
                $names[$who] = is_array($u) ? trim(($u['user_first'] ?? '') . ' ' . ($u['user_last'] ?? '')) : '';
            }
            $row[] = $esc($names[$who] ?? '') ?: $dash;
            $rows[] = $row;
        }

        $headers = array_values($headers);
        $headers[] = 'Logged';
        $headers[] = 'By';

        $from_ts = $fromdate ? strtotime($fromdate) : false;
        $to_ts   = $todate ? strtotime($todate) : false;

        $temp = [
            'asset'     => $asset_arr,
            'type'      => $this->asset_type_array['title'] ?? '',
            'log_title' => $log_arr['title'] ?? 'Log',
            'details'   => $details,
            'headers'   => $headers,
            'rows'      => $rows,
            'site_name' => $this->site_name(),
            'range'     => ($from_ts && $to_ts) ? date('M j, Y', $from_ts) . ' – ' . date('M j, Y', $to_ts) : 'All entries',
            'generated' => date('M j, Y g:ia'),
            'by'        => trim(($this->session['user']['user_first'] ?? '') . ' ' . ($this->session['user']['user_last'] ?? '')),
            'wide'      => count($headers) > 6,
        ];

        return Templater::fill_template($this->module_path . '/assets/templates/content-log-report.twig', null, $temp);
    }

    private function get_log_list(mixed $assets_id)
    {
        $asset_arr = $this->get_asset($assets_id);
        $asset_type = $this->asset_type_array;
        $logs = $asset_type["field_groups"];
        $return = [];
        foreach ($logs as $log) {

            if ($log['featured'] < 1) {
                $log['logger_link'] = $this->create_logger_link($log['asset_field_groups_id'], $assets_id);
                $log['viewlink'] = $this->create_view_log_link($log['asset_field_groups_id'], $assets_id);
                $log['reportlink'] = $this->create_report_log_link($log['asset_field_groups_id'], $assets_id);
                $log['QRlink'] = $this->asset_link_qrcode_download_button($asset_arr['title'], 'Scan to submit ' . $log['title'], $log['logger_link'], 'view and print link to log ' . $log['title']);
                $log['entry_count'] = $this->get_log_entry_count($log['asset_field_groups_id'],$assets_id);
                $return[] = $log;
            }
        }

        return $return;
    }

    private function get_log_entry_count(mixed $asset_field_groups_id, mixed $assets_id)
    {
        $count = $this->db->select("SELECT COUNT(DISTINCT submission_instance) as count FROM asset_log WHERE assets_id=:assets_id AND asset_field_groups_id=:asset_field_groups_id AND deleted<1", ['assets_id' => $assets_id,'asset_field_groups_id' => $asset_field_groups_id],1);

        if(isset($count['count'])) {
            return $count['count'];
        } else {
            return 0;
        }
    }

    /**
     * What someone has out right now, as plain rows, for core's profile page
     * (core 2.68.0), which draws its own table. One row per checkout; the
     * text is escaped by the template that prints it.
     *
     * @return array<int,array{title:string,type:string,since:string,reason:string,href:string}>
     */
    public function checked_out_rows(int $user_id): array
    {
        if ($user_id < 1) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT co.from_date, co.checkout_reason, a.assets_id, a.title, t.title AS type_title
               FROM asset_checkout co
               JOIN assets a ON a.assets_id = co.assets_id
               LEFT JOIN asset_types t ON t.asset_types_id = a.asset_types_id
              WHERE co.user_id = :user_id AND co.deleted = 0 AND co.from_date < NOW() AND (co.to_date IS NULL OR co.to_date > NOW())
              ORDER BY t.title, co.from_date',
            ['user_id' => $user_id]
        ) ?: [];

        $out = [];
        foreach ($rows as $row) {
            if (trim((string) $row['title']) === '') {
                continue;
            }
            $out[] = [
                'title'  => (string) $row['title'],
                'type'   => (string) ($row['type_title'] ?? ''),
                'since'  => $row['from_date'] ? date('M Y', strtotime((string) $row['from_date'])) : '',
                'reason' => (string) ($row['checkout_reason'] ?? ''),
                'href'   => $this->internal_links['asset'] . '/' . (int) $row['assets_id'],
            ];
        }

        return $out;
    }

    public function items_i_currently_checked_out(mixed $user_id)
    {
        $my_co = $this->db->select('SELECT co.*,a.*, t.title as type_title, t.alt_checkout_form FROM asset_checkout co LEFT JOIN assets a on co.assets_id = a.assets_id LEFT JOIN asset_types t on a.asset_types_id = t.asset_types_id WHERE co.asset_checkout_id IN (SELECT MIN(co2.asset_checkout_id) FROM asset_checkout co2 LEFT JOIN assets a2 on co2.assets_id = a2.assets_id WHERE co2.from_date < NOW() AND (co2.to_date IS NULL OR co2.to_date>NOW()) AND co2.user_id=:user_id GROUP BY a2.asset_types_id, co2.from_date) ORDER BY co.from_date ',['user_id'=>$user_id]);
        $temp = [];
        foreach ($my_co as $checkout) {
            $checkout['checkin_message'] = ($checkout['alt_checkout_form']>'') ? "Go <a href='{$checkout['alt_checkout_form']}'>here</a> and navigate to the checkin section.":'Scan the QR code on the asset.';
            $checkout['asset_link'] = $this->internal_links['asset'] . '/' . $checkout['assets_id'];
             $temp['types'][$checkout['type_title']][$checkout['assets_id']] = $checkout;
        }

        return Templater::fill_template($this->module_path . '/assets/templates/content-items_i_currently_checked_out.twig', null, $temp);
    }




    public function widget($get=[], $post=[]) {
        if ($this->may_see_widget()) {
            return $this->widget_get_my_assets($this->session['user']['user_id']);
        }
        return '';
    }

    /** Who gets the widget and its search: anyone the module lets in, reporters too. */
    private function may_see_widget(): bool
    {
        return $this->signed_in() && ($this->is_admin || $this->is_reporter || $this->is_user);
    }

    /**
     * The dashboard widget (1.11.0): what you hold, from the same list query,
     * and a live search over every asset you may see (1.11.2). It links its own
     * widget.css — the dashboard loads no module's stylesheet.
     *
     * A shell and a fragment: the search box sits OUTSIDE #am_widget_results,
     * which ajax_widget_search() replaces, so typing never loses focus.
     */
    public function widget_get_my_assets($user_id): string
    {
        unset($this->core->template['content_wrapper_class']);

        $css = $this->module_path . '/assets/css/widget.css';

        return Templater::fill_template($this->module_path . '/assets/templates/widget.twig', value_array: [
            'results'  => $this->widget_results('', (int) $user_id),
            'links'    => $this->internal_links,
            'useclass' => __CLASS__,
            'css'      => $this->modules_folder . '/' . $this->module_name . '/assets/css/widget.css' . (is_file($css) ? '?v=' . filemtime($css) : ''),
        ]);
    }

    /** The widget's live search: the fragment for what is typed, or what you hold when the box is empty. */
    public function ajax_widget_search($get, $post): string
    {
        if (!$this->may_see_widget()) {
            return $this->login_prompt();
        }

        return $this->widget_results(ListView::query($post), $this->me());
    }

    /** How many matches the widget lists before it points at the full list. */
    private const WIDGET_LIMIT = 6;

    /**
     * The widget's fragment. With nothing searchable typed: what is with you.
     * Otherwise: the first matches across every type you may see (switched-off
     * assets left out, as the list does by default), each saying where it
     * stands, and a link to the full list carrying the search.
     */
    private function widget_results(string $q, int $user_id): string
    {
        $types     = array_keys($this->visible_types());
        $searching = Search::has_terms($q);

        [$base, $bind] = $this->list_base($types, $searching ? $q : '');

        if ($searching) {
            $filter = "x.status <> 'off'";
            $count  = $this->db->select("SELECT COUNT(*) AS n FROM ({$base}) x WHERE {$filter}", $bind, 1);
            $total  = (int) ($count['n'] ?? 0);
            $order  = 'x.title, x.assets_id';
        } else {
            $filter = "x.holder_id = :widget_me AND x.status <> 'off'";
            $bind['widget_me'] = $user_id;
            $total  = 0;
            $order  = 'x.type_title, x.title';
        }

        $rows = $this->db->select("SELECT x.* FROM ({$base}) x WHERE {$filter} ORDER BY {$order} LIMIT " . self::WIDGET_LIMIT, $bind) ?: [];

        $terms   = Search::terms($q);
        $terms   = $searching ? array_merge($terms['words'], $terms['phrases']) : [];
        $details = $this->key_details(array_column($rows, 'assets_id'));
        foreach ($rows as $k => $row) {
            $rows[$k] = $this->decorate_list_row($row, $details[(int) $row['assets_id']] ?? [], $terms);
        }

        return Templater::fill_template($this->module_path . '/assets/templates/widget-results.twig', value_array: [
            'rows'      => $rows,
            'searching' => $searching,
            'q'         => $q,
            'total'     => $total,
            'all_url'   => $this->internal_links['index'] . '?q=' . rawurlencode($q),
            'mine'      => $this->internal_links['index'] . '?status=mine',
        ]);
    }

    private function show_checked_in(mixed $asset_type_array=[])
    {
        //dump($asset_type_array);
        $ret = [];
        if(count($asset_type_array)>0) {
            $assets = $asset_type_array['assets'];
            if (count($assets)>0) {
                foreach ($assets as $asset) {
                    if($asset['can_checkout']>0) {
                        if(!$this->is_checked_out($asset['assets_id'])) {
                            $asset['date_ordered'] = date('Y-m-d',strtotime($asset['date_ordered']));
                            $ret[$asset['assets_id']] = $asset;
                        }
                    }
                }
            }
        }
        return $ret;
    }

    private function show_checked_out(mixed $asset_type_array=[])
    {

        //dump($asset_type_array);
        $ret = [];
        if(count($asset_type_array)>0) {
            $assets = $asset_type_array['assets'];
            if (count($assets)>0) {
                foreach ($assets as $asset) {
                    if($asset['can_checkout']>0) {
                        if($this->is_checked_out($asset['assets_id'])) {
                            $asset['date_ordered'] = date('Y-m-d',strtotime($asset['date_ordered']));
                            $ret[$asset['assets_id']] = $asset;
                        }
                    }
                }
            }
        }
        return $ret;
    }

    // get available items for checkout
    public function get_check_out_type($checked='in', $not_these_types=[], $type_id=null) {

        $res = [];
        $findinset = '';
        $noththesetypes = '';
        $fis = [];
        // create fin_in_set() SQL function calls for each of my roles
        foreach ($this->session['user_roles'] ?? [] as $id) {
            $fis[] = "find_in_set($id,at.checkout_roles)";
         }

        // if we're looking for items that are checked in, set the SQL statement to not include those that are presently checked out
        if($checked=='in') {
            $in = 'NOT IN';
        } else { // else, show the ones that ARE available to check out (because they are checked in)
            $in = 'IN';
        }

        // finish setting up the find_in_set() SQL
        if(count($fis)>0) {
            $findinset = '(' . implode(' OR ',$fis) . ') OR at.checkout_roles IS NULL';
        } else {
            $findinset = 'at.checkout_roles IS NULL';
        }

        // we are looking at the check in/out status for one asset type
        if (isset($type_id)) {

            $res = $this->db->select('SELECT at.title as type, at.checkout_roles, a.* FROM assets a LEFT JOIN asset_types at on a.asset_types_id = at.asset_types_id
                     WHERE  (
                         a.can_checkout > 0 AND a.assets_id '.$in.' (
                             SELECT assets_id
                             FROM asset_checkout ac
                             WHERE (from_date < NOW() AND (to_date IS NULL OR to_date > NOW())) AND deleted=0 GROUP BY assets_id
                         )
             AND ' . $findinset . '
                         )
              AND a.deleted=0 AND a.asset_types_id=:asset_types_id AND a.is_active>0
              ORDER BY a.date_ordered DESC, a.title', ['asset_types_id' => $type_id]);
            $res = self::first_of_each($res ?: [], ['date_ordered', 'asset_types_id', 'title']);

        } else { //we are looking at all asset types

            // except these types I exclude
            if(count($not_these_types) > 0) {
                $noththesetypes = ' AND at.asset_types_id NOT IN (' . implode(',',$not_these_types) . ')';
            }
            // get all available
            $res = $this->db->select('SELECT at.title as type, at.checkout_roles, a.* FROM assets a LEFT JOIN asset_types at on a.asset_types_id = at.asset_types_id
                     WHERE  (
                         a.can_checkout > 0 AND a.assets_id '.$in.' (
                             SELECT assets_id
                             FROM asset_checkout ac
                             WHERE (from_date < NOW() AND (to_date IS NULL OR to_date > NOW())) AND deleted=0 GROUP BY assets_id
                         )
             AND ' . $findinset . '
                         )
            '. $noththesetypes . '  AND a.deleted=0 AND a.is_active>0
              ORDER BY a.date_ordered, a.title', []);
            $res = self::first_of_each($res ?: [], ['asset_types_id', 'title']);
        }

        //dump($res);
        return $res;
    }

    /**
     * One row for each distinct $keys, the one with the lowest assets_id,
     * in the order the rows came. What get_check_out_type() used to ask SQL for
     * with a GROUP BY over a.*, which MySQL 8 refuses under ONLY_FULL_GROUP_BY
     * (1.11.12). The all-types branch used to group by `a.title AND is_active>0`,
     * one asset per type; it is now one per type and title, filtered on active.
     * Keys compare as the _ci columns do: case and trailing spaces ignored.
     */
    private static function first_of_each(array $rows, array $keys): array
    {
        $pick = [];
        foreach ($rows as $i => $row) {
            $k = implode("\0", array_map(
                static fn($c) => ($row[$c] ?? null) === null ? "\1" : 'v' . mb_strtolower(rtrim((string) $row[$c], ' ')),
                $keys
            ));
            if (!isset($pick[$k]) || (int) $row['assets_id'] < (int) $rows[$pick[$k]]['assets_id']) {
                $pick[$k] = $i;
            }
        }
        $keep = array_flip($pick);

        return array_values(array_filter($rows, static fn($i) => isset($keep[$i]), ARRAY_FILTER_USE_KEY));
    }

    // get available items for checkout
    public function get_check_out_type_dressed($inorout='in', $not_these_types=[],$type_id=null,$no_title=null) {

        $co_array = $this->get_check_out_type($inorout,$not_these_types,$type_id);
        $tmp['links'] = $this->internal_links;
        $tmp['core'] = $this->core;
        $tmp['no_title'] = $no_title;

        if($inorout=='out') {
            //dump($co_array);
        }

        if(count($co_array) > 0) {

            // dress up the results
            foreach ($co_array as $item_arr) {

                // sort items by type
                $types[$item_arr['type']][] = $item_arr;
            }
            $tmp['assets'] = $types;
            //dump($tmp['assets']);
        } else {

            // return empty results with a message
            $tmp['noresults'] = "There are no items available for checkout.";
        }
        //slap that content into a template
        $res = ($inorout==='in') ? Templater::fill_template($this->module_path . '/assets/templates/content-available-for-checkout.twig', null, $tmp) : Templater::fill_template($this->module_path . '/assets/templates/content-unavailable-for-checkout.twig', null, $tmp);

        return $res;
    }

    public function notify_manager_of_checkout($asset_checkout_id,$indefinite=null)
    {

        //get newly created reservation
        if ($res = $this->get_asset_checkout($asset_checkout_id)) {

            $user = $this->userObj->get_user($res['co_user_id']);
            $asset_manager_email = $res['asset_manager_email'];
            $from = $this->core->config['smtp']['from_email_address'];
            $temp = $res;
            $temp = array_merge($temp,$user);
            //dump($temp);
            $temp['user_link'] = $this->userObj->get_user_link($res['co_user_id']);
            $temp['core'] = $this->core->config;
            $temp['core']['app_css_folder'] = $this->core->app_css_folder;
            $temp['core']['app_js_folder'] = $this->core->app_js_folder;
            $temp['image'] = $this->core->full_base_web_url . $temp['image'];
            $temp['template'] = 'checkout email';
            $temp['module_folder'] = $this->modules_folder . '/' . $this->module_name;
            $temp['site_name'] = $this->site_name();
            $temp['date_range'] = $this->date_range_to_string($res['from_date'], $res['to_date']);
            // tell template this is for a checkout
            $temp['out'] = 1;

            if(isset($indefinite)) {
                $user_sub = "The asset {$res['asset_title']} has been assigned to you.";
                $manager_sub = "{$res['asset_title']} has been assigned to {$user['user_first']} {$user['user_last']}";
                $user_template = $this->module_path . '/assets/templates/email-wrapper-receipt-assigned.twig';
                $manager_template = $this->module_path . '/assets/templates/email-wrapper-receipt-manager-assigned.twig';
            } else {
                $user_sub = "You have successfully checked out {$res['asset_title']}";
                $manager_sub = "{$res['asset_title']} has been checked out by {$user['user_first']} {$user['user_last']}";
                $user_template = $this->module_path . '/assets/templates/email-wrapper-receipt.twig';
                $manager_template = $this->module_path . '/assets/templates/email-wrapper-receipt-manager.twig';
            }

            //send receipt to user
            $body = Templater::fill_template($user_template, null, $temp);
            if($_SESSION['debug']) {
                Mailer::sendamail2($this->core->config['webmaster_email'], "[debug] You have successfully checked out {$res['asset_title']}", $body, $from, $from);
            } else {
                Mailer::sendamail2($user['user_email'], $user_sub, $body, $from, $from);
            }

            // asset manager template
            $body2 = Templater::fill_template($manager_template, null, $temp);
            if($_SESSION['debug']) {
                Mailer::sendamail2($this->core->config['webmaster_email'], "[debug] {$res['asset_title']} has been checked out by {$user['user_first']} {$user['user_last']}", $body2, $user['user_email'], $user['user_email']);
            } else {
                //send notice to asset manager
                Mailer::sendamail2($asset_manager_email, $manager_sub, $body2, $user['user_email'], $user['user_email']);
            }

        }
    }

    public function notify_manager_of_checkin($asset_checkout_id)
    {

        //get newly created reservation
        if ($res = $this->get_asset_checkout($asset_checkout_id)) {

            $user = $this->userObj->get_user($res['co_user_id']);
            $asset_manager_email = $res['asset_manager_email'];
            $from = $this->core->config['smtp']['from_email_address'];
            $temp = $res;
            $temp = array_merge($temp,$user);
            //dump($temp);
            $temp['user_link'] = $this->userObj->get_user_link($res['co_user_id']);
            $temp['core'] = $this->core->config;
            $temp['core']['app_css_folder'] = $this->core->app_css_folder;
            $temp['core']['app_js_folder'] = $this->core->app_js_folder;
            $temp['image'] = $this->core->full_base_web_url . $temp['image'];
            $temp['template'] = 'checkout email';
            $temp['module_folder'] = $this->modules_folder . '/' . $this->module_name;
            $temp['site_name'] = $this->site_name();
            $temp['date_range'] = $this->date_range_to_string($res['from_date'], $res['to_date']);
            // tell template this is for a checkin
            $temp['in'] = 1;

            //send receipt to user
            $body = Templater::fill_template($this->module_path . '/assets/templates/email-wrapper-receipt.twig', null, $temp);
            if($_SESSION['debug']) {
                Mailer::sendamail2($this->core->config['webmaster_email'], "[debug] You have successfully checked in {$res['asset_title']}", $body, $from, $from);
            } else {
                Mailer::sendamail2($user['user_email'], "You have successfully checked in {$res['asset_title']}", $body, $from, $from);
            }

            // asset manager template
            $body2 = Templater::fill_template($this->module_path . '/assets/templates/email-wrapper-receipt-manager.twig', null, $temp);

            if($_SESSION['debug']) {
                Mailer::sendamail2($this->core->config['webmaster_email'], "[debug] {$res['asset_title']} has been returned by {$user['user_first']} {$user['user_last']}", $body2, $user['user_email'], $user['user_email']);
            } else {
                //send notice to asset manager
                Mailer::sendamail2($asset_manager_email, "{$res['asset_title']} has been returned by {$user['user_first']} {$user['user_last']}", $body2, $user['user_email'], $user['user_email']);
            }

        }
    }

    /**
     * Is the physical-lockers add-on here and switched on (1.13.6)? Its class
     * is named as a string so AssetManager loads with the folder gone.
     */
    public static function lockers_available(Core $core): bool
    {
        return class_exists('estuaries_modules\\CheckoutLockers\\CheckoutLockers')
            && Modules::is_enabled($core, 'CheckoutLockers');
    }

    /* =========================================================================
     * USER GUIDE
     * =========================================================================
     * The guide ships as partials under assets/templates/guide-*.twig so the
     * same words serve every audience: everyone gets the everyday section, a
     * reports manager gets the reporting part as well, an admin gets the
     * administration part. It is assembled here rather than with {% include %},
     * which this framework's single-template ArrayLoader cannot resolve.
     *
     * Consumed by estuaries\WelcomeEmail through the 'welcome' block in
     * config.php, which passes the recipient's module role names because that
     * block sets 'guide_takes_roles'.
     * ---------------------------------------------------------------------- */

    /**
     * Guide sections in reading order, and the roles that receive each.
     *
     * 'paths' and 'user' have no roles listed because everybody gets them. An
     * admin appears against every other section, because an admin can do
     * anything in this module — the same reason set_roles() has that role imply
     * the narrower ones.
     */
    const GUIDE_SECTIONS = [
        'paths'   => [],
        'user'    => [],
        'admin'   => ['[Asset Manager] Admin'],
        'types'   => ['[Asset Manager] Admin', '[Asset Manager] Type Manager'],
        'reports' => ['[Asset Manager] Admin', '[Asset Manager] Reports Manager'],
    ];

    /**
     * Render the guide for the person receiving it.
     *
     * @param array $role_names this module's roles held by the recipient, as
     *                          named in config.php. Empty renders the whole
     *                          document, which is what you want when previewing
     *                          it rather than mailing it.
     */
    public function guide_html(array $role_names = []): string
    {

        $parts = [];

        foreach (self::GUIDE_SECTIONS as $section => $roles_for_section) {
            //someone may hold several of these roles; the map is keyed by
            //section, so each one is still added at most once and in order
            if (empty($roles_for_section)
                || empty($role_names)
                || array_intersect($roles_for_section, $role_names)
            ) {
                $parts[] = $section;
            }
        }

        return $this->guide_parts_html($parts);
    }

    /** These guide partials, in order, filled with the module's absolute addresses. */
    private function guide_parts_html(array $parts): string
    {
        //links in email cannot be relative
        $vars = [
            'base_url' => $this->absolute_url(),
            //the page itself, not its /m~ base: the tabs' addresses hang off it
            'home'     => $this->core->full_base_web_url . ($this->internal_links['index'] ?? ''),
        ];
        $html = '';

        foreach ($parts as $part) {
            if (!preg_match('/^[a-z]+$/', (string) $part)) {
                continue;
            }

            $file = $this->module_path . '/assets/templates/guide-' . $part . '.twig';

            if (is_file($file)) {
                $html .= Templater::fill_template($file, null, $vars);
            }
        }

        return $html;
    }

    /** The name this site goes by, for email headers and footers — never Maryland Sea Grant. */
    private function site_name(): string
    {
        $name = trim((string) ($this->core->site['site_name'] ?? ''));

        return $name !== '' ? $name : 'this site';
    }

    /**
     * An ABSOLUTE url for one of this module's routes.
     *
     * $this->base_url (url_up_to_module) is site-RELATIVE. Fine for a link on
     * the page, wrong for anything that leaves it: in an email a relative href
     * resolves against the mail client's own document rather than the site.
     *
     * Pass the route path with its leading slash, and with underscores in the
     * method name already turned into slashes — the framework derives a route's
     * path that way, so rout_asset_thing would live at /asset/thing.
     */
    private function absolute_url(string $route_path = ''): string
    {

        return $this->core->full_base_web_url
             . $this->url_up_to_module
             . $route_path;
    }

}