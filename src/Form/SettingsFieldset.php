<?php declare(strict_types=1);

namespace EasyAdmin\Form;

use Common\Form\Element as CommonElement;
use Laminas\Form\Element;
use Laminas\Form\Fieldset;
use Omeka\Form\Element as OmekaElement;

class SettingsFieldset extends Fieldset
{
    protected $label = 'Easy Admin'; // @translate

    protected $elementGroups = [
        'easy_admin_assets' => 'Easy Admin: assets', // @translate
        'easy_admin_thumbnails' => 'Easy Admin: thumbnails', // @translate
        'easy_admin_watermark' => 'Easy Admin: watermark of the thumbnails', // @translate
        'easy_admin_files' => 'Easy Admin: files and uploads', // @translate
        'easy_admin' => 'Easy Admin', // @translate
        'maintenance' => 'Maintenance and tests', // @translate
    ];

    /**
     * @var array
     */
    protected $thumbnailTypes = [];

    public function init(): void
    {
        $this
            ->setAttribute('id', 'easy-admin')
            ->setOption('element_groups', $this->elementGroups)

            ->add([
                'name' => 'easyadmin_administrator_name',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'general',
                    'label' => 'Administrator name', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_administrator_name',
                ],
            ])

            ->add([
                'name' => 'easyadmin_no_reply_email',
                'type' => CommonElement\OptionalEmail::class,
                'options' => [
                    'element_group' => 'general',
                    'label' => 'No reply email for automatic messages and notifications', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_no_reply_email',
                ],
            ])

            ->add([
                'name' => 'easyadmin_no_reply_name',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'general',
                    'label' => 'No reply name', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_no_reply_name',
                ],
            ])

            ->add([
                'name' => 'easyadmin_interface',
                'type' => CommonElement\OptionalMultiCheckbox::class,
                'options' => [
                    'element_group' => 'display',
                    'label' => 'Elements to display in resources admin pages', // @translate
                    'info' => 'For button "Previous/Next", an issue exists on some versions of mysql database. Mariadb is working fine.', // @translate
                    'value_options' => [
                        'resource_public_view' => 'Button "Public view"', // @translate
                        'resource_previous_next' => 'Buttons "Previous/Next"', // @translate
                    ],
                    'use_hidden_element' => true,
                ],
                'attributes' => [
                    'id' => 'easyadmin_interface',
                ],
            ])

            ->add([
                'name' => 'easyadmin_settings_enhancements',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'display',
                    'label' => 'Enhance settings pages with a filter and a section navigation', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_settings_enhancements',
                ],
            ])

            ->add([
                'name' => 'easyadmin_admin_color',
                'type' => OmekaElement\ColorPicker::class,
                'options' => [
                    'element_group' => 'display',
                    'label' => 'Color of the admin interface', // @translate
                    'info' => 'The sidebar, the logo, the buttons, the block of the sites and the borders are derived from this color. Useful to distinguish instances, for example a test one from the production one.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_admin_color',
                ],
            ])

            ->add([
                'name' => 'easyadmin_skip_lazy_loading',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'display',
                    'label' => 'Load all thumbnails at once (skip lazy loading)', // @translate
                    'info' => 'By default, the thumbnails are loaded only when they are displayed, so a page with many media is loaded quickly.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_skip_lazy_loading',
                ],
            ])

            ->add([
                'name' => 'easyadmin_rights_reviewer_delete_all',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'editing',
                    'label' => 'Allow the reviewer to delete any resource', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_rights_reviewer_delete_all',
                ],
            ])

            ->add([
                'name' => 'easyadmin_quick_template',
                'type' => CommonElement\OptionalResourceTemplateSelect::class,
                'options' => [
                    'element_group' => 'editing',
                    'label' => 'Add a button to create resources directly from a template', // @translate
                    'empty_option' => '',
                ],
                'attributes' => [
                    'id' => 'easyadmin_quick_template',
                    'multiple' => true,
                    'class' => 'chosen-select',
                    'data-placeholder' => 'Select resource templates…', // @translate'
                ],
            ])

            ->add([
                'name' => 'easyadmin_quick_class',
                'type' => CommonElement\OptionalResourceClassSelect::class,
                'options' => [
                    'element_group' => 'editing',
                    'label' => 'Add a button to create resources directly from a template specified with a class', // @translate
                    'query' => ['used' => true],
                    'empty_option' => '',
                    'term_as_value' => true,
                ],
                'attributes' => [
                    'id' => 'easyadmin_quick_class',
                    'multiple' => true,
                    'class' => 'chosen-select',
                    'data-placeholder' => 'Select resource classes…', // @translate'
                ],
            ])

            ->add([
                'name' => 'easyadmin_asset_media_types',
                'type' => OmekaElement\ArrayTextarea::class,
                'options' => [
                    'element_group' => 'easy_admin_assets',
                    'label' => 'Asset: allowed media types', // @translate
                    'info' => 'Additional media types allowed for assets. Common image types (jpeg, png, gif, webp) are included by default. One media type per line.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_asset_media_types',
                    'placeholder' => "image/apng\nimage/avif\nimage/svg+xml\napplication/pdf",
                ],
            ])
            ->add([
                'name' => 'easyadmin_asset_extensions',
                'type' => CommonElement\ArrayText::class,
                'options' => [
                    'element_group' => 'easy_admin_assets',
                    'label' => 'Asset: allowed extensions', // @translate
                    'info' => 'Additional extensions allowed for assets. Common image extensions (jpg, jpeg, png, gif, webp) are included by default. Separate with spaces.', // @translate
                    'value_separator' => ' ',
                ],
                'attributes' => [
                    'id' => 'easyadmin_asset_extensions',
                    'placeholder' => 'apng avif svg pdf',
                ],
            ])

            ->add([
                'name' => 'easyadmin_disable_thumbnails',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'easy_admin_thumbnails',
                    'label' => 'Disable creation of thumbnails', // @translate
                    'info' => 'Skip creation of derivative images, for example to speed up imports. Recreate them later with the check and fix task.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_disable_thumbnails',
                ],
            ])
            ->add([
                'name' => 'easyadmin_thumbnail_metadata_types',
                'type' => CommonElement\OptionalMultiCheckbox::class,
                'options' => [
                    'element_group' => 'easy_admin_thumbnails',
                    'label' => 'Thumbnails with the metadata of the original file and the properties below', // @translate
                    'info' => 'Keep the exif, iptc and xmp metadata of the original file and write the selected properties in these thumbnails (thumbnailers ImageMagick, Imagick, GD and Vips). The metadata enlarge the small thumbnails. The jpeg quality of a thumbnail type can be set in the config with the option "quality" (thumbnails/types/xxx/options/quality).', // @translate
                    'value_options' => $this->getThumbnailTypeOptions(),
                ],
                'attributes' => [
                    'id' => 'easyadmin_thumbnail_metadata_types',
                    'required' => false,
                ],
            ])
            ->add([
                'name' => 'easyadmin_thumbnail_metadata_properties',
                'type' => CommonElement\OptionalPropertySelect::class,
                'options' => [
                    'element_group' => 'easy_admin_thumbnails',
                    'label' => 'Properties to write in the metadata of the thumbnails', // @translate
                    'info' => 'The public values of the media, else of the item, are written in the iptc and xmp metadata of the jpeg thumbnails selected above. The main dublin core terms (title, creator, subject, description, identifier, rights) are mapped to the standard fields.', // @translate
                    'term_as_value' => true,
                    'prepend_value_options' => [
                        'all' => 'All public properties', // @translate
                    ],
                    'empty_option' => '',
                ],
                'attributes' => [
                    'id' => 'easyadmin_thumbnail_metadata_properties',
                    'class' => 'chosen-select',
                    'multiple' => true,
                    'data-placeholder' => 'Select properties…', // @translate
                ],
            ])
            ->add([
                'name' => 'easyadmin_thumbnail_metadata_properties_exclude',
                'type' => CommonElement\OptionalPropertySelect::class,
                'options' => [
                    'element_group' => 'easy_admin_thumbnails',
                    'label' => 'Properties to exclude from the metadata of the thumbnails', // @translate
                    'info' => 'Used when all public properties are written.', // @translate
                    'term_as_value' => true,
                    'empty_option' => '',
                ],
                'attributes' => [
                    'id' => 'easyadmin_thumbnail_metadata_properties_exclude',
                    'class' => 'chosen-select',
                    'multiple' => true,
                    'data-placeholder' => 'Select properties…', // @translate
                ],
            ])
            ->add([
                'name' => 'easyadmin_thumbnail_watermark_asset',
                'type' => OmekaElement\Asset::class,
                'options' => [
                    'element_group' => 'easy_admin_watermark',
                    'label' => 'Watermark of the thumbnails (transparent png)', // @translate
                    'info' => 'The watermark is overlaid in the center of all the thumbnails when they are created, so they should be recreated after a change, with the task "Thumbnails (derivatives)" of the checks and fixes, where another watermark and other options can be specified. The original files are not modified.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_thumbnail_watermark_asset',
                ],
            ])
            ->add([
                'name' => 'easyadmin_thumbnail_watermark_opacity',
                'type' => Element\Number::class,
                'options' => [
                    'element_group' => 'easy_admin_watermark',
                    'label' => 'Opacity of the watermark (%)', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_thumbnail_watermark_opacity',
                    'min' => 1,
                    'max' => 100,
                ],
            ])
            ->add([
                'name' => 'easyadmin_thumbnail_watermark_size',
                'type' => Element\Number::class,
                'options' => [
                    'element_group' => 'easy_admin_watermark',
                    'label' => 'Size of the watermark (% of the thumbnail)', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_thumbnail_watermark_size',
                    'min' => 1,
                    'max' => 100,
                ],
            ])
            ->add([
                'name' => 'easyadmin_local_path',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'easy_admin_files',
                    'label' => 'Default upload folder', // @translate
                    'info' => 'Default folder for file uploads. Must be inside /files but not in protected directories (original, asset, large, medium, square).', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_local_path',
                    'placeholder' => '/var/www/html/files/upload', // @translate
                ],
            ])
            ->add([
                'name' => 'easyadmin_local_paths',
                'type' => OmekaElement\ArrayTextarea::class,
                'options' => [
                    'element_group' => 'easy_admin_files',
                    'label' => 'Additional folders', // @translate
                    'info' => 'Additional folders available in the file manager. One path per line. Protected Omeka directories (original, asset, derivatives) are always available for browsing but are read-only.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_local_paths',
                    'rows' => 3,
                ],
            ])
            ->add([
                'name' => 'easyadmin_user_directories',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'easy_admin_files',
                    'label' => 'Enable per-user directories', // @translate
                    'info' => 'Each user who can create items gets a private directory for uploads and imports. Administrators can browse all user directories. Files are accessible for import via their filesystem path.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_user_directories',
                ],
            ])
            ->add([
                'name' => 'easyadmin_disable_csrf',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'easy_admin',
                    'label' => 'Disable CSRF check for uploads', // @translate
                    'info' => 'May be required with some VPN/proxy configurations.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_disable_csrf',
                ],
            ])
            ->add([
                'name' => 'easyadmin_allow_empty_files',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'easy_admin_files',
                    'label' => 'Allow empty files', // @translate
                    'info' => 'Allow uploading empty files. Requires disabling file validation or adding media type "application/x-empty" in main settings.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_allow_empty_files',
                ],
            ])
            ->add([
                'name' => 'easyadmin_config_apply_button',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'easy_admin',
                    'label' => 'Add an "Apply" button on the config form of each module', // @translate
                    'info' => 'Save the settings and stay on the config form instead of returning to the module list.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_config_apply_button',
                ],
            ])

            ->add([
                'name' => 'easyadmin_addon_notify_version_inactive',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'general',
                    'label' => 'Notify new versions for inactive modules', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_addon_notify_version_inactive',
                ],
            ])
            ->add([
                'name' => 'easyadmin_addon_notify_version_dev',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'general',
                    'label' => 'Notify development versions of modules', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_addon_notify_version_dev',
                ],
            ])

            ->add([
                'name' => 'easyadmin_local_store_base_uri',
                'type' => CommonElement\OptionalUrl::class,
                'options' => [
                    'element_group' => 'maintenance',
                    'label' => 'Base url of files (dev/test)', // @translate
                    'info' => 'Serve file from this base url (for example a production server). Useful to work on a copy of the database without the files.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_local_store_base_uri',
                    'placeholder' => 'https://example.org/files',
                ],
            ])
            ->add([
                'name' => 'easyadmin_local_store_fake_images',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'maintenance',
                    'label' => 'Fake images (dev/test)', // @translate
                    'info' => 'Replace the images by fake ones, for example when the server of the files is protected. The other files keep their url.', // @translate
                    'value_options' => [
                        '' => 'No', // @translate
                        'placeholder' => 'Grey placeholders, without any request', // @translate
                        'wikimedia' => 'Images of Wikipedia (Wikimedia Commons) matching the keyword below', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'easyadmin_local_store_fake_images',
                    'value' => '',
                ],
            ])
            ->add([
                'name' => 'easyadmin_local_store_wikimedia_keyword',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'maintenance',
                    'label' => 'Keyword for the images of Wikipedia', // @translate
                    'info' => 'The search is limited to the "Quality images" of Wikimedia Commons, reviewed by the community. Prefer a neutral keyword, for example "landscape", "lighthouse" or "flower". The images are downloaded once into "files/fake/" by a background job, so the visitors do not request the servers of Wikimedia.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_local_store_wikimedia_keyword',
                    'placeholder' => 'landscape',
                ],
            ])
            ->add([
                'name' => 'easyadmin_mail_test_copy',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'maintenance',
                    'label' => 'Emails of a test copy', // @translate
                    'info' => 'A copy of the database contains the real accounts and the real recipients of the notifications, so they may receive the emails of the tests (password, registration, contact, contribution…). All the emails sent through Omeka are managed.', // @translate
                    'value_options' => [
                        '' => 'Send normally', // @translate
                        'redirect' => 'Redirect all emails to the address below, with the original recipients in the subject', // @translate
                        'team' => 'Send only to the domains of the team below and skip the other recipients', // @translate
                        'capture' => 'Send nothing and write the emails in "files/mailcapture/"', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'easyadmin_mail_test_copy',
                    'value' => '',
                ],
            ])
            ->add([
                'name' => 'easyadmin_mail_redirect_to',
                'type' => CommonElement\OptionalEmail::class,
                'options' => [
                    'element_group' => 'maintenance',
                    'label' => 'Email to redirect all emails to', // @translate
                    'info' => 'Without address, the emails are captured.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_mail_redirect_to',
                ],
            ])
            ->add([
                'name' => 'easyadmin_mail_team_domains',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'maintenance',
                    'label' => 'Email domains of the team', // @translate
                    'info' => 'Domains separated by a space or a comma. Without domain, the one of the administrator email is used.', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_mail_team_domains',
                    'placeholder' => 'example.org, example.net',
                ],
            ])

            ->add([
                'name' => 'easyadmin_display_exception',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'maintenance',
                    'label' => 'Display error on screen', // @translate
                    'info' => 'This option helps fix issues and should be unset in production. For development, use the key "APPLICATION_ENV" in file .htaccess.', // @translate
                    'value_options' => [
                        '' => 'No', // @translate
                        'admin' => 'Admin only', // @translate
                        'all' => 'All (short use only)', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'easyadmin_display_exception',
                    'required' => false,
                ],
            ])

            ->add([
                'name' => 'easyadmin_maintenance_mode',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'maintenance',
                    'label' => 'Set Omeka under maintenance', // @translate
                    'label_attributes' => [
                        'style' => 'display: block;',
                    ],
                    'value_options' => [
                        '' => 'No', // @translate
                        'anonymous' => 'Public front-end blocked for anonymous visitors', // @translate
                        'admin' => 'Public front-end blocked for anybody except global admin', // @translate
                        'public' => 'Public front-end blocked for anybody', // @translate
                        'backend' => 'Admin back-end blocked for anybody except global admin (public front-end remains open)', // @translate
                        'lockdown' => 'Admin back-end and public front-end blocked for anybody except global admin', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'easyadmin_maintenance_mode',
                    'required' => false,
                    'value' => '',
                ],
            ])
            ->add([
                'name' => 'easyadmin_maintenance_text',
                'type' => OmekaElement\CkeditorInline::class,
                'options' => [
                    'element_group' => 'maintenance',
                    'label' => 'Text to display for maintenance', // @translate
                ],
                'attributes' => [
                    'id' => 'easyadmin_maintenance_text',
                    'rows' => 12,
                    'placeholder' => 'This site is down for maintenance. Please contact the site administrator for more information.', // @translate
                ],
            ])
        ;
    }

    protected function getThumbnailTypeOptions(): array
    {
        $options = [];
        foreach ($this->thumbnailTypes as $type => $thumbnailType) {
            $options[$type] = sprintf('%s (%spx)', $type, $thumbnailType['constraint'] ?? '?');
        }
        return $options;
    }

    public function setThumbnailTypes(array $thumbnailTypes): self
    {
        $this->thumbnailTypes = $thumbnailTypes;
        return $this;
    }
}
