export type AppFooterPhone = {
    display: string;
    tel: string;
};

export type AppFooterHelp = {
    tickets_url: string | null;
};

export type AppFooterContact = {
    subtitle: string;
    intro: string;
    email: string;
    email_subject: string;
    phones: AppFooterPhone[];
    working_hours: string;
};

export type AppFooterShare = {
    product_name: string;
    company_name: string;
    company_url: string;
    privacy_url: string;
    terms_url: string;
    copyright_year: number;
    version: string;
    version_label: string;
    help: AppFooterHelp;
    contact: AppFooterContact;
};
