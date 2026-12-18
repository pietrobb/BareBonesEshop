<?php
/** POST action dispatch for admin transports. */

function handlePost(string $page, string $action): void {
    if (!Security::csrfValidate()) {
        setFlash('err', I18n::t('admin.msg.csrf_invalid'));
        return;
    }
    if (!adminCatalogWriteAllowed($page)) return; // R72 (review round 31, medium 3)

    match("{$page}:{$action}") {
        'product:save'   => handleProductSave(),
        'product:related_save' => handleProductRelatedSave(),
        'product:duplicate' => handleProductDuplicate(),
        'product:variants_save' => handleProductVariantsSave(),
        'products:bulk'  => handleBulkAction(),
        'categories:save' => handleCategorySave(),
        'categories:delete' => handleCategoryDelete(),
        'brands:save'    => handleBrandSave(),
        'brands:delete'  => handleBrandDelete(),
        'promotions:save' => handlePromotionSave(),
        'promotions:delete' => handlePromotionDelete(),
        'price_lists:save' => handlePriceListSave(),
        'price_lists:prices' => handlePriceListPrices(),
        'price_lists:delete' => handlePriceListDelete(),
        'customer_groups:save' => handleCustomerGroupSave(), 'customer_groups:delete' => handleCustomerGroupDelete(),
        'companies:save' => handleCompanySave(), 'companies:delete' => handleCompanyDelete(), 'customer:b2b' => handleCustomerB2b(),
        'suppliers:save' => handleSupplierSave(), 'suppliers:delete' => handleSupplierDelete(), 'suppliers:products' => handleSupplierProducts(),
        'purchase_orders:create' => handlePurchaseOrderCreate(), 'purchase_orders:receive' => handlePurchaseOrderReceive(),
        'order:status'   => handleOrderStatus(),
        'orders:bulk_status' => handleOrdersBulkStatus(),
        'order:payment_transition' => handleOrderPaymentTransition(),
        'order:refund_request' => handleOrderRefundRequest(), 'order:refund_manual' => handleOrderManualRefund(), 'order:refund_retry' => handleOrderRefundRetry(), 'order:refund_release' => handleOrderRefundRelease(), 'order:refund_confirm' => handleOrderRefundConfirm(), 'order:email_resend' => handleOrderEmailResend(), 'order:payment_link' => handleOrderPaymentLink(), 'order:digital_deliver' => handleOrderDigitalDeliver(), 'order:refund_payout' => handleOrderRefundPayout(), 'order:refund_payout_cancel' => handleOrderRefundPayoutCancel(), 'order:refund_payout_iban' => handleOrderRefundPayoutIban(), 'order:refund_payout_link' => handleOrderRefundPayoutLink(),
        'order_new:create' => handleOrderNew(), 'order:items_edit' => handleOrderItemsEdit(),
        // A store invoicing in its own accounting system: "Issue invoice" is refused (uploadedInvoicesRefuseIssue()).
        'order:invoice_issue' => function_exists('adminInvoicesExternal') && adminInvoicesExternal() ? uploadedInvoicesRefuseIssue(Security::int($_GET['id'] ?? 0)) : handleOrderInvoiceIssue(),
        'order:invoice_resend' => handleOrderInvoiceResend(), 'order:invoice_upload' => handleOrderInvoiceUpload(), 'order:invoice_upload_send' => handleOrderInvoiceUploadSend(), 'order:invoice_upload_delete' => handleOrderInvoiceUploadDelete(),
        'order:shipment_create' => handleOrderShipmentCreate(), 'order:shipment_ship' => handleOrderShipmentShip(),
        'order:shipment_tracking' => handleOrderShipmentTracking(), 'order:shipment_cancel' => handleOrderShipmentCancel(), 'order:shipment_refused_back' => handleOrderShipmentRefusedBack(),
        'order:shipment_label' => handleOrderShipmentLabel(), 'order:packeta_validate' => handleOrderPacketaValidate(), 'shipping:packeta_save' => handlePacketaSettingsSave(),
        'awaiting_payment:confirm' => handleAwaitingPaymentConfirm(),
        'import:upload'  => handleImportUpload(),
        'cache:flush'    => handleCacheFlush(),
        'cache:rebuild'  => handleCacheRebuild(),
        'gdpr:anonymize' => handleGdprAnonymize(),
        'gdpr:export'    => handleGdprExport(),
        'page_edit:save' => handleCmsPageSave(),
        'pages:delete'   => handleCmsPageDelete(),
        'content:save'   => handleContentSave(),
        'content:delete' => handleContentDelete(),
        'attribute:save' => handleAttributeSave(),
        'attributes:delete' => handleAttributeDelete(),
        'warehouse:save'    => handleWarehouseSave(),
        'warehouse:stock_transfer' => handleWarehouseStockTransfer(),
        'warehouses:delete' => handleWarehouseDelete(),
        'feed:save'         => handleFeedSave(),
        'feeds:delete'      => handleFeedDelete(),
        'feeds:sync'        => handleFeedSync(),
        'shipping:method_save' => handleShippingMethodSave(),
        'shipping:file_method_save' => handleShippingFileMethodSave(),
        'shipping:method_delete' => handleShippingMethodDelete(),
        'shipping:zone_save' => handleShippingZoneSave(),
        'shipping:zone_delete' => handleShippingZoneDelete(),
        'shipping:country_save' => handleShippingCountrySave(),
        'shipping:country_delete' => handleShippingCountryDelete(),
        'shipping:rate_save' => handleShippingRateSave(),
        'shipping:rate_delete' => handleShippingRateDelete(),
        'payments:method_save' => handlePaymentMethodSave(),
        'payments:method_delete' => handlePaymentMethodDelete(),
        'payments:country_save' => handlePaymentCountrySave(),
        'payments:country_delete' => handlePaymentCountryDelete(),
        'payments:shipping_save' => handlePaymentShippingSave(),
        'payments:shipping_delete' => handlePaymentShippingDelete(),
        'digital_assets:save' => handleDigitalAssetSave(),
        'digital_assets:toggle' => handleDigitalAssetToggle(),
        'reviews:approve' => handleReviewModerate('approved'), 'reviews:reject' => handleReviewModerate('rejected'),
        'rma:status'      => handleRmaStatus(),
        'complaints:status' => handleComplaintStatus(),
        'customer:status' => handleCustomerStatus(),
        'admin_users:create' => handleAdminUserCreate(),
        'admin_users:status' => handleAdminUserStatus(),
        'admin_users:role' => handleAdminUserRole(),
        'admin_users:password' => handleAdminUserPassword(),
        'admin_users:mfa' => handleAdminUserMfa(),
        'admin_users:revoke_sessions' => handleAdminUserRevokeSessions(),
        'admin_users:grant' => handleAdminUserGrant(),
        'my_account:password' => handleMyAccountPassword(), 'my_account:mfa' => handleMyAccountMfa(),
        'email_templates:save' => handleEmailTemplateSave(), 'email_templates:preview' => handleEmailTemplatePreview(), 'email_templates:reset' => handleEmailTemplateReset(),
        'mail:save' => handleMailDeliverySave(), 'mail:test' => handleMailDeliveryTest(),
        'integrations:save' => handleIntegrationsSave(), 'integrations:packeta_refresh' => handleIntegrationsPacketaRefresh(),
        'integrations:staging' => handleIntegrationsStaging(), 'integrations:test_alert' => handleIntegrationsTestAlert(),
        'backups:create' => handleBackupsCreate(), 'backups:download' => handleBackupsDownload(),
        'backups:restore' => handleBackupsRestore(), 'backups:upload' => handleBackupsUpload(), 'backups:leftovers' => handleBackupsLeftovers(),
        'stores:save' => handleStoreSettingsSave(), 'stores:domains' => handleStoreSettingsSave(true),
        'stores:add' => handleStoreAdd(),
        'stores:remove' => handleStoreRemove(),
        'stores:legal_save' => handleStoreLegalSave(),
        default          => null,
    };
}

/**
 * R72 (review round 31, medium 3): a POST of a catalog page writes the catalog every store with the same catalog_scope
 * sells, so it needs the page's permission in each of them (as shipping and payments for their provider scope). Was: the
 * store being worked in only — a manager of "cz" repriced and archived the default store's products. False: refused (flash).
 * R73 (review round 31, low 10): review moderation too. */
function adminCatalogWriteAllowed(string $page): bool {
    $permission = [
        'products' => 'products.edit', 'product' => 'products.edit', 'attributes' => 'products.edit', 'attribute' => 'products.edit',
        'digital_assets' => 'products.edit', 'reviews' => 'products.edit', 'categories' => 'categories.edit', 'brands' => 'categories.edit', 'import' => 'import',
        'warehouses' => 'import', 'warehouse' => 'import', 'suppliers' => 'import', 'purchase_orders' => 'import', 'feeds' => 'import', 'feed' => 'import',
    ][$page] ?? null;
    if ($permission === null || AdminStoreScope::canEveryCatalogStore($permission, StoreContext::current()->catalogId(), Bootstrap::stores(), $_SESSION)) return true;
    setFlash('err', I18n::t('admin.catalog.every_store'));
    return false;
}
