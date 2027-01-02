-- Gateway details were never saved on subscriptions, only on their completed checkout.
UPDATE `featherpanel_billingplans_subscriptions` s
JOIN `featherpanel_billingplans_gateway_checkouts` c ON c.`subscription_id` = s.`id`
SET s.`payment_gateway` = c.`gateway`,
    s.`gateway_subscription_id` = c.`gateway_subscription_id`,
    s.`gateway_customer_id` = c.`gateway_customer_id`,
    s.`auto_renew_via_gateway` = 1
WHERE c.`status` = 'completed'
  AND c.`gateway_subscription_id` IS NOT NULL
  AND c.`gateway_subscription_id` != ''
  AND s.`gateway_subscription_id` IS NULL;
