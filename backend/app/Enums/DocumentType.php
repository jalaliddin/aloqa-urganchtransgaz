<?php

declare(strict_types=1);

namespace App\Enums;

enum DocumentType: string
{
    use HasOptions;

    case UztransgazOrder = 'uztransgaz_order';
    case CompanyOrder = 'company_order';
    case CommissionComposition = 'commission_composition';
    case CommissionProtocol = 'commission_protocol';
    case TechnicalConclusion = 'technical_conclusion';
    case WorkPermit = 'work_permit';
    case Agreement = 'agreement';
    case DismantlingAct = 'dismantling_act';
    case WarehouseReceipt = 'warehouse_receipt';
    case WriteOff = 'write_off';
    case LeaveInPlaceDecision = 'leave_in_place_decision';
    case TechnicalPassport = 'technical_passport';
    case OldScheme = 'old_scheme';
    case IncidentAct = 'incident_act';
    case ComparisonAct = 'comparison_act';
    case AuthorityAppeal = 'authority_appeal';
    case AuthorityResponse = 'authority_response';
    case OfficialDecision = 'official_decision';
    // Supporting documents of dismantling expenses
    case Timesheet = 'timesheet';
    case Waybill = 'waybill';
    case FuelReceipt = 'fuel_receipt';
    case ServiceAct = 'service_act';
    case Contract = 'contract';
    case PaymentDocument = 'payment_document';
    case Photo = 'photo';
    case Video = 'video';
    case Other = 'other';

    /**
     * Documents that can support a theft as established: an act, a comparison act, the authorities'
     * reply or an official decision. An outgoing appeal, a photo or "other" alone is not enough.
     *
     * @return list<self>
     */
    public static function incidentBasis(): array
    {
        return [self::IncidentAct, self::ComparisonAct, self::AuthorityResponse, self::OfficialDecision];
    }

    /**
     * Documents that support an expense line (timesheet, waybill, receipt / invoice, service act, contract, payment).
     *
     * @return list<self>
     */
    public static function expenseBasis(): array
    {
        return [self::Timesheet, self::Waybill, self::FuelReceipt, self::ServiceAct, self::Contract, self::PaymentDocument];
    }
}
