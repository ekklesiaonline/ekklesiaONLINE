<?php

namespace MemberPortal\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Public legal and security disclosure documents.
 */
class PublicLegal extends BaseController
{
    public function privacyPolicy(): string
    {
        return $this->renderDocument('privacy');
    }

    public function termsOfService(): string
    {
        return $this->renderDocument('terms');
    }

    public function securityTxt(): ResponseInterface
    {
        $path = ROOTPATH . 'public/.well-known/security.txt';
        $body = is_file($path) ? (string) file_get_contents($path) : '';
        $response = $this->response ?? service('response');

        return $response
            ->setStatusCode(200)
            ->setHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->setBody($body);
    }

    private function renderDocument(string $document): string
    {
        $isPrivacy = $document === 'privacy';

        return view('home/legal_document', [
            'document'      => $document,
            'page_title'    => lang($isPrivacy ? 'Legal.privacyTitle' : 'Legal.termsTitle'),
            'last_updated'  => lang($isPrivacy ? 'Legal.privacyLastUpdated' : 'Legal.termsLastUpdated'),
            'intro'         => lang($isPrivacy ? 'Legal.privacyIntro' : 'Legal.termsIntro'),
            'sections'      => $isPrivacy ? $this->privacySections() : $this->termsSections(),
            'contact_email' => 'privacy@ekklessia.online',
        ]);
    }

    private function privacySections(): array
    {
        return [
            [
                'heading'         => 'privacyScopeTitle',
                'paragraphs'      => ['privacyScopeP1', 'privacyScopeP2'],
                'list'            => [
                    'privacyScopeLiPersonal',
                    'privacyScopeLiSensitive',
                    'privacyScopeLiSpecial',
                    'privacyScopeLiChurch',
                ],
                'paragraphsAfter' => ['privacyScopeP3', 'privacyScopeP4'],
            ],
            [
                'heading'         => 'privacyDataTitle',
                'paragraphs'      => ['privacyDataP1'],
                'list'            => [
                    'privacyDataLiAccount',
                    'privacyDataLiPeople',
                    'privacyDataLiSacramental',
                    'privacyDataLiParticipation',
                    'privacyDataLiFinance',
                    'privacyDataLiCommunications',
                    'privacyDataLiTechnical',
                ],
                'paragraphsAfter' => ['privacyDataP2', 'privacyDataP3'],
            ],
            [
                'heading'         => 'privacySourcesTitle',
                'paragraphs'      => ['privacySourcesP1'],
                'list'            => [
                    'privacySourcesLiDirect',
                    'privacySourcesLiChurch',
                    'privacySourcesLiHousehold',
                    'privacySourcesLiImport',
                    'privacySourcesLiAutomatic',
                    'privacySourcesLiIntegrations',
                    'privacySourcesLiDirectories',
                ],
                'paragraphsAfter' => ['privacySourcesP2'],
            ],
            [
                'heading'         => 'privacyUseTitle',
                'paragraphs'      => ['privacyUseP1'],
                'list'            => [
                    'privacyUseLiAccounts',
                    'privacyUseLiSecurity',
                    'privacyUseLiMinistry',
                    'privacyUseLiCommunication',
                    'privacyUseLiAbuse',
                    'privacyUseLiOperations',
                    'privacyUseLiCompliance',
                    'privacyUseLiAggregate',
                ],
                'paragraphsAfter' => ['privacyUseP2', 'privacyUseP3', 'privacyUseP4'],
            ],
            [
                'heading'         => 'privacyCookiesTitle',
                'paragraphs'      => ['privacyCookiesP1'],
                'list'            => [
                    'privacyCookiesLiSession',
                    'privacyCookiesLiRemember',
                    'privacyCookiesLiDevice',
                    'privacyCookiesLiLocale',
                    'privacyCookiesLiCsrf',
                ],
                'paragraphsAfter' => ['privacyCookiesP2'],
            ],
            [
                'heading'         => 'privacyGoogleTitle',
                'paragraphs'      => ['privacyGoogleP1'],
                'list'            => [
                    'privacyGoogleLiScopes',
                    'privacyGoogleLiSend',
                    'privacyGoogleLiNoRead',
                    'privacyGoogleLiTokens',
                    'privacyGoogleLiRevoke',
                ],
                'paragraphsAfter' => ['privacyGoogleP2', 'privacyGoogleP3'],
            ],
            [
                'heading'         => 'privacyCommunicationsTitle',
                'paragraphs'      => ['privacyCommunicationsP1'],
                'list'            => [
                    'privacyCommunicationsLiRequired',
                    'privacyCommunicationsLiAdministrative',
                    'privacyCommunicationsLiMinistry',
                ],
                'paragraphsAfter' => ['privacyCommunicationsP2', 'privacyCommunicationsP3'],
            ],
            [
                'heading'         => 'privacySharingTitle',
                'paragraphs'      => ['privacySharingP1'],
                'list'            => [
                    'privacySharingLiAuthorized',
                    'privacySharingLiProviders',
                    'privacySharingLiIntegrations',
                    'privacySharingLiAdvisers',
                    'privacySharingLiLegal',
                    'privacySharingLiTransfer',
                    'privacySharingLiAggregate',
                ],
                'paragraphsAfter' => ['privacySharingP2'],
            ],
            [
                'heading'         => 'privacySecurityTitle',
                'paragraphs'      => ['privacySecurityP1'],
                'list'            => [
                    'privacySecurityLiScoping',
                    'privacySecurityLiAuthentication',
                    'privacySecurityLiAudit',
                    'privacySecurityLiTransit',
                    'privacySecurityLiAtRest',
                    'privacySecurityLiHashes',
                    'privacySecurityLiAccess',
                ],
                'paragraphsAfter' => ['privacySecurityP2'],
            ],
            [
                'heading'         => 'privacyRetentionTitle',
                'paragraphs'      => ['privacyRetentionP1'],
                'list'            => [
                    'privacyRetentionLiSessions',
                    'privacyRetentionLiDevices',
                    'privacyRetentionLiRemember',
                    'privacyRetentionLiGoogle',
                    'privacyRetentionLiSuppression',
                    'privacyRetentionLiAudit',
                    'privacyRetentionLiMinistry',
                    'privacyRetentionLiBackups',
                ],
                'paragraphsAfter' => ['privacyRetentionP2'],
            ],
            [
                'heading'         => 'privacyRightsTitle',
                'paragraphs'      => ['privacyRightsP1'],
                'list'            => [
                    'privacyRightsLiAccess',
                    'privacyRightsLiCorrect',
                    'privacyRightsLiDelete',
                    'privacyRightsLiRestrict',
                    'privacyRightsLiPortability',
                    'privacyRightsLiWithdraw',
                    'privacyRightsLiCommunications',
                    'privacyRightsLiAdvertising',
                    'privacyRightsLiSensitive',
                    'privacyRightsLiAppeal',
                    'privacyRightsLiNonDiscrimination',
                    'privacyRightsLiComplaint',
                ],
                'paragraphsAfter' => ['privacyRightsP2', 'privacyRightsP3'],
            ],
            [
                'heading'    => 'privacyMinorsTitle',
                'paragraphs' => ['privacyMinorsP1', 'privacyMinorsP2', 'privacyMinorsP3'],
            ],
            [
                'heading'    => 'privacyTransfersTitle',
                'paragraphs' => ['privacyTransfersP1', 'privacyTransfersP2'],
            ],
            [
                'heading'    => 'privacyThirdPartyTitle',
                'paragraphs' => ['privacyThirdPartyP1', 'privacyThirdPartyP2'],
            ],
            [
                'heading'    => 'privacyChangesContactTitle',
                'paragraphs' => ['privacyChangesContactP1', 'privacyChangesContactP2'],
            ],
        ];
    }

    private function termsSections(): array
    {
        return [
            [
                'heading'    => 'termsAgreementTitle',
                'paragraphs' => ['termsAgreementP1', 'termsAgreementP2'],
            ],
            [
                'heading'    => 'termsResponsibilitiesTitle',
                'paragraphs' => ['termsResponsibilitiesP1'],
                'list'       => [
                    'termsResponsibilitiesLiAuthority',
                    'termsResponsibilitiesLiAccuracy',
                    'termsResponsibilitiesLiCredentials',
                    'termsResponsibilitiesLiRoles',
                    'termsResponsibilitiesLiReview',
                    'termsResponsibilitiesLiLaw',
                ],
            ],
            [
                'heading'    => 'termsAccountsTitle',
                'paragraphs' => ['termsAccountsP1', 'termsAccountsP2'],
            ],
            [
                'heading'    => 'termsAcceptableUseTitle',
                'paragraphs' => ['termsAcceptableUseP1'],
                'list'       => [
                    'termsAcceptableUseLiUnlawful',
                    'termsAcceptableUseLiAccess',
                    'termsAcceptableUseLiInterference',
                    'termsAcceptableUseLiMalware',
                    'termsAcceptableUseLiReverse',
                    'termsAcceptableUseLiEmail',
                ],
            ],
            [
                'heading'    => 'termsDataTitle',
                'paragraphs' => ['termsDataP1', 'termsDataP2'],
            ],
            [
                'heading'    => 'termsGoogleTitle',
                'paragraphs' => ['termsGoogleP1', 'termsGoogleP2'],
            ],
            [
                'heading'    => 'termsRecordsTitle',
                'paragraphs' => ['termsRecordsP1', 'termsRecordsP2'],
            ],
            [
                'heading'    => 'termsAvailabilityTitle',
                'paragraphs' => ['termsAvailabilityP1', 'termsAvailabilityP2'],
            ],
            [
                'heading'    => 'termsIpTerminationTitle',
                'paragraphs' => ['termsIpTerminationP1', 'termsIpTerminationP2'],
            ],
            [
                'heading'    => 'termsLiabilityLawTitle',
                'paragraphs' => ['termsLiabilityLawP1', 'termsLiabilityLawP2', 'termsLiabilityLawP3'],
            ],
        ];
    }
}
