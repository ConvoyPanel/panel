<script setup lang="ts">
const invite = {
  name: '{{ $name }}',
  link: '{{ $link }}',
  expiry: '{{ $expiry }}',
}
</script>

<template>
  <Layout title="Set up your account" preheader="An account has been created for you on Convoy.">
    <CardContent>
      <Paragraph>Hello {{ invite.name }},</Paragraph>
      <Spacer class="h-2" />
      <Paragraph>An account has been created for you on Convoy.</Paragraph>
      <Spacer class="h-4" />
      <Action :href="invite.link">Set your password</Action>
      <Spacer class="h-4" />
      <Hint>This link works once and expires in {{ invite.expiry }}.</Hint>
    </CardContent>

    <LinkFallback :href="invite.link" />

    <CardFooter>
      If you weren't expecting this, ignore it. The account can't be used until the link is.
    </CardFooter>

    <template #footer>
      You received this because an administrator created a Convoy account for this address.
    </template>
  </Layout>
</template>
