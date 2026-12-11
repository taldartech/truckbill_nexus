export const CertificationPersona = {
    BrokerBranch: 'broker-branch',
    Owner: 'owner',
    SuperAdmin: 'super-admin',
    Public: 'public',
} as const;

export type CertificationPersonaId =
    (typeof CertificationPersona)[keyof typeof CertificationPersona];
