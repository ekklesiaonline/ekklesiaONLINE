<?php

namespace MemberPortal\Controllers;

use App\Controllers\BaseController;

/**
 * Public legal documents required for OAuth consent-screen review.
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
                'heading'    => 'privacyScopeTitle',
                'paragraphs' => ['privacyScopeP1', 'privacyScopeP2'],
            ],
            [
                'heading'    => 'privacyDataTitle',
                'paragraphs' => ['privacyDataP1'],
                'list'       => [
                    'privacyDataLiAccount',
                    'privacyDataLiPeople',
                    'privacyDataLiSacramental',
                    'privacyDataLiParticipation',
                    'privacyDataLiFinance',
                    'privacyDataLiOperations',
                ],
            ],
            [
                'heading'    => 'privacyUseTitle',
                'paragraphs' => ['privacyUseP1'],
                'list'       => [
                    'privacyUseLiAccess',
                    'privacyUseLiMinistry',
                    'privacyUseLiFinance',
                    'privacyUseLiCommunication',
                    'privacyUseLiSecurity',
                    'privacyUseLiOperations',
                ],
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
                'paragraphsAfter' => ['privacyGoogleP2'],
            ],
            [
                'heading'         => 'privacySharingTitle',
                'paragraphs'      => ['privacySharingP1'],
                'list'            => [
                    'privacySharingLiAuthorized',
                    'privacySharingLiProviders',
                    'privacySharingLiIntegrations',
                    'privacySharingLiLegal',
                    'privacySharingLiAggregate',
                ],
                'paragraphsAfter' => ['privacySharingP2'],
            ],
            [
                'heading'    => 'privacySecurityRetentionTitle',
                'paragraphs' => ['privacySecurityRetentionP1', 'privacySecurityRetentionP2'],
            ],
            [
                'heading'         => 'privacyRightsTitle',
                'paragraphs'      => ['privacyRightsP1'],
                'list'            => [
                    'privacyRightsLiAccess',
                    'privacyRightsLiGoogle',
                    'privacyRightsLiCommunication',
                ],
                'paragraphsAfter' => ['privacyRightsP2'],
            ],
            [
                'heading'    => 'privacyMinorsTitle',
                'paragraphs' => ['privacyMinorsP1'],
            ],
            [
                'heading'    => 'privacyTransfersTitle',
                'paragraphs' => ['privacyTransfersP1'],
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
