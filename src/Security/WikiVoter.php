<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

final class WikiVoter extends Voter
{
    public const string EDIT = 'wiki.edit';
    public const string PUBLISH = 'wiki.publish';
    public const string REVIEW = 'wiki.review';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::EDIT, self::PUBLISH, self::REVIEW], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return $token->getUser() !== null && in_array('ROLE_WIKI_EDITOR', $token->getRoleNames(), true);
    }
}
