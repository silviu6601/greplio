<?php

namespace App\Constants;

class IndustryBusinessType
{
    public const HEALTHCARE = 'healthcare';

    public const DENTAL = 'dental';

    public const MED_SPA = 'med_spa';

    public const SPA_SALON = 'spa_salon';

    public const BEAUTY_SALON = 'beauty_salon';

    public const BARBERSHOP = 'barbershop';

    public const NAIL_SALON = 'nail_salon';

    public const GYM = 'gym';

    public const FITNESS_STUDIO = 'fitness_studio';

    public const YOGA_STUDIO = 'yoga_studio';

    public const MARTIAL_ARTS = 'martial_arts';

    public const WELLNESS_CENTER = 'wellness_center';

    public const HOTEL = 'hotel';

    public const RESTAURANT = 'restaurant';

    public const CAFE = 'cafe';

    public const BAR_PUB = 'bar_pub';

    public const RETAIL = 'retail';

    public const ECOMMERCE = 'ecommerce';

    public const AUTO_REPAIR = 'auto_repair';

    public const CAR_DEALERSHIP = 'car_dealership';

    public const HOME_SERVICES = 'home_services';

    public const PLUMBER = 'plumber';

    public const ELECTRICIAN = 'electrician';

    public const HVAC = 'hvac';

    public const ROOFING = 'roofing';

    public const CLEANING_SERVICES = 'cleaning_services';

    public const MOVING_COMPANY = 'moving_company';

    public const PEST_CONTROL = 'pest_control';

    public const LAW_FIRM = 'law_firm';

    public const ACCOUNTING_FIRM = 'accounting_firm';

    public const REAL_ESTATE = 'real_estate';

    public const PROPERTY_MANAGEMENT = 'property_management';

    public const INSURANCE_AGENCY = 'insurance_agency';

    public const FINANCIAL_ADVISOR = 'financial_advisor';

    public const PROFESSIONAL_SERVICES = 'professional_services';

    public const B2B_SERVICES = 'b2b_services';

    public const B2C_SERVICES = 'b2c_services';

    public const LOCAL_SERVICES = 'local_services';

    public const VETERINARY = 'veterinary';

    public const PET_SERVICES = 'pet_services';

    public const DAYCARE = 'daycare';

    public const EDUCATION_TRAINING = 'education_training';

    public const FRANCHISE = 'franchise';

    public const AGENCY = 'agency';

    public const LOCAL_SEO_AGENCY = 'local_seo_agency';

    public const REPUTATION_AGENCY = 'reputation_agency';

    public const OTHER = 'other';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_keys(self::options());
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::HEALTHCARE => __('Healthcare'),
            self::DENTAL => __('Dental'),
            self::MED_SPA => __('Med Spa'),
            self::SPA_SALON => __('Spa / Salon'),
            self::BEAUTY_SALON => __('Beauty Salon'),
            self::BARBERSHOP => __('Barbershop'),
            self::NAIL_SALON => __('Nail Salon'),
            self::GYM => __('Gym'),
            self::FITNESS_STUDIO => __('Fitness Studio'),
            self::YOGA_STUDIO => __('Yoga Studio'),
            self::MARTIAL_ARTS => __('Martial Arts'),
            self::WELLNESS_CENTER => __('Wellness Center'),
            self::HOTEL => __('Hotel'),
            self::RESTAURANT => __('Restaurant'),
            self::CAFE => __('Cafe'),
            self::BAR_PUB => __('Bar / Pub'),
            self::RETAIL => __('Retail'),
            self::ECOMMERCE => __('Ecommerce'),
            self::AUTO_REPAIR => __('Auto Repair'),
            self::CAR_DEALERSHIP => __('Car Dealership'),
            self::HOME_SERVICES => __('Home Services'),
            self::PLUMBER => __('Plumber'),
            self::ELECTRICIAN => __('Electrician'),
            self::HVAC => __('HVAC'),
            self::ROOFING => __('Roofing'),
            self::CLEANING_SERVICES => __('Cleaning Services'),
            self::MOVING_COMPANY => __('Moving Company'),
            self::PEST_CONTROL => __('Pest Control'),
            self::LAW_FIRM => __('Law Firm'),
            self::ACCOUNTING_FIRM => __('Accounting Firm'),
            self::REAL_ESTATE => __('Real Estate'),
            self::PROPERTY_MANAGEMENT => __('Property Management'),
            self::INSURANCE_AGENCY => __('Insurance Agency'),
            self::FINANCIAL_ADVISOR => __('Financial Advisor'),
            self::PROFESSIONAL_SERVICES => __('Professional Services'),
            self::B2B_SERVICES => __('B2B Services'),
            self::B2C_SERVICES => __('B2C Services'),
            self::LOCAL_SERVICES => __('Local Services'),
            self::VETERINARY => __('Veterinary'),
            self::PET_SERVICES => __('Pet Services'),
            self::DAYCARE => __('Daycare'),
            self::EDUCATION_TRAINING => __('Education / Training'),
            self::FRANCHISE => __('Franchise'),
            self::AGENCY => __('Agency'),
            self::LOCAL_SEO_AGENCY => __('Local SEO Agency'),
            self::REPUTATION_AGENCY => __('Reputation Agency'),
            self::OTHER => __('Other'),
        ];
    }
}
