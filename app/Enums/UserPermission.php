<?php

namespace App\Enums;

/**
 * Everything a role can allow. Each value is also a Gate ability, so
 * `Gate::allows('view-audit-log')` is true for a user whose roles grant it.
 */
enum UserPermission: string
{
    case ManageUsers = 'manage-users';
    case ManageRoles = 'manage-roles';
    case ViewBusinessSettings = 'view-business-settings';
    case EditBusinessSettings = 'edit-business-settings';
    case ViewAuditLog = 'view-audit-log';

    case ApprovePurchaseOrders = 'approve-purchase-orders';
    case ApproveStockAdjustments = 'approve-stock-adjustments';
    case ApproveCreditLimitOverrides = 'approve-credit-limit-overrides';
    case CancelConfirmedDocuments = 'cancel-confirmed-documents';
    case CloseDocumentRemainders = 'close-document-remainders';
    case ViewReports = 'view-reports';

    case ManageSuppliers = 'manage-suppliers';
    case CreatePurchaseOrders = 'create-purchase-orders';
    case ConfirmPurchaseOrders = 'confirm-purchase-orders';

    case ManageCustomers = 'manage-customers';
    case CreateQuotations = 'create-quotations';
    case CreateSalesOrders = 'create-sales-orders';
    case CreateInvoices = 'create-invoices';
    case RecordPayments = 'record-payments';

    case RecordGoodsReceipts = 'record-goods-receipts';
    case RecordDeliveries = 'record-deliveries';
    case TransferStock = 'transfer-stock';
    case RunStockCounts = 'run-stock-counts';
}
