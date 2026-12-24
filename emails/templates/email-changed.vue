<script setup lang="ts">
import { t } from '../lib/blade'

const change = {
  ip: '{{ $ipAddress }}',
}
</script>

<template>
  <Layout :title="t('Your email was changed')" :preheader="t('Your Convoy account has a new email address.')">
    <CardContent>
      <Paragraph>{{ t('The email of your Convoy account was just changed to :email. Sign in with that address from now on.', 'email') }}</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>{{ t('If you made this change, you can ignore this email.') }}</Paragraph>
    </CardContent>

    @if ($ipAddress)
    <CardContent variant="rows">
      <CardDetail :label="t('Requested from')" :value="change.ip" last />
    </CardContent>
    @endif

    <!-- No button for a password reset: the link would go to the new address. -->
    <CardContent>
      <Paragraph>{{ t("If you didn't, someone else has access to your account. Contact your hosting provider.") }}</Paragraph>
    </CardContent>

    <template #footer>
      {{ t('You received this because this was the address of your Convoy account.') }}
    </template>
  </Layout>
</template>
