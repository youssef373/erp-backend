<?php

namespace App\Enums;

/**
 * The five PRD roles and what each one may do. This is the table the seeder
 * writes to the database.
 */
enum UserRole: string
{
    case Admin = 'admin';
    case Manager = 'manager';
    case PurchasingOfficer = 'purchasing-officer';
    case SalesRep = 'sales-rep';
    case WarehouseKeeper = 'warehouse-keeper';

    /**
     * The permissions this role is seeded with.
     *
     * Admin is granted each permission rather than bypassing the checks, so a
     * business rule such as "nobody approves their own document" still applies
     * to an Admin.
     *
     * @return list<UserPermission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Admin => UserPermission::cases(),
            self::Manager => [
                UserPermission::ApprovePurchaseOrders,
                UserPermission::ApproveStockAdjustments,
                UserPermission::ApproveCreditLimitOverrides,
                UserPermission::CancelConfirmedDocuments,
                UserPermission::CloseDocumentRemainders,
                UserPermission::ViewReports,
            ],
            self::PurchasingOfficer => [
                UserPermission::ManageSuppliers,
                UserPermission::CreatePurchaseOrders,
                UserPermission::ConfirmPurchaseOrders,
            ],
            self::SalesRep => [
                UserPermission::ManageCustomers,
                UserPermission::CreateQuotations,
                UserPermission::CreateSalesOrders,
                UserPermission::CreateInvoices,
                UserPermission::RecordPayments,
            ],
            self::WarehouseKeeper => [
                UserPermission::RecordGoodsReceipts,
                UserPermission::RecordDeliveries,
                UserPermission::TransferStock,
                UserPermission::RunStockCounts,
            ],
        };
    }
}
