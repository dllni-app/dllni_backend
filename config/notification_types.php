<?php

declare(strict_types=1);

return [
    'default_locale' => 'ar',
    'fallback_locale' => 'en',
    'module_icons' => [
        'cleaning' => '/images/notifications/cleaning.svg',
        'supermarket' => '/images/notifications/supermarket.svg',
        'restaurant' => '/images/notifications/restaurant.svg',
        'delivery' => '/images/notifications/delivery.svg',
    ],
    'types' => [
        'cleaning.neighborhood.created' => [
            'legacy_type' => 'cleaning_neighborhood_created',
            'module' => 'cleaning',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'حي جديد متاح للعمل',
                    'body' => 'تمت إضافة حي ":neighborhood_name" إلى مناطق الخدمة. يمكنك تحديث مناطق عملك إذا رغبت.',
                ],
                'en' => [
                    'title' => 'New work neighborhood available',
                    'body' => 'The neighborhood ":neighborhood_name" was added to the service areas. You can update your work areas if you wish.',
                ],
            ],
        ],
        'cleaning.worker.trust_changed' => [
            'legacy_type' => 'cleaning_worker_trust_changed',
            'module' => 'cleaning',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم تحديث نقاط الثقة',
                    'body' => 'تم تعديل نقاط الثقة من :score_before إلى :score_after (:delta).',
                ],
                'en' => [
                    'title' => 'Trust score updated',
                    'body' => 'Your trust score changed from :score_before to :score_after (:delta).',
                ],
            ],
        ],
        'cleaning.booking.new_order_request' => [
            'legacy_type' => 'new_order',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'طلب جديد',
                    'body' => 'طلب تنظيف جديد: :booking_number. قم بقبوله أو رفضه خلال الوقت المحدد.',
                ],
                'en' => [
                    'title' => 'New order request',
                    'body' => 'A new cleaning booking :booking_number is waiting for your response.',
                ],
            ],
        ],
        'cleaning.booking.extension_request' => [
            'legacy_type' => 'extension_request',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'طلب تمديد وقت',
                    'body' => 'العميل يطلب تمديد وقت الحجز. قم بقبول أو رفض الطلب.',
                ],
                'en' => [
                    'title' => 'Extension request',
                    'body' => 'The customer requested an extension for this booking.',
                ],
            ],
        ],
        'cleaning.booking.dispute_opened' => [
            'legacy_type' => 'dispute_opened',
            'module' => 'cleaning',
            'category' => 'system',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'نزاع مفتوح',
                    'body' => 'تم فتح نزاع على إحدى حجوزاتك. يرجى الرد على الشكوى.',
                ],
                'en' => [
                    'title' => 'Dispute opened',
                    'body' => 'A dispute was opened for one of your bookings. Please review it.',
                ],
            ],
        ],
        'cleaning.booking.created' => [
            'legacy_type' => 'cleaning_booking_created',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم إنشاء طلب تنظيف',
                    'body' => 'تم إنشاء طلب التنظيف رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Cleaning order created',
                    'body' => 'Cleaning booking :booking_number has been created.',
                ],
            ],
        ],
        'cleaning.booking.updated' => [
            'legacy_type' => 'cleaning_booking_updated',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم تحديث طلب التنظيف',
                    'body' => 'تم تحديث طلب التنظيف رقم :booking_number إلى الحالة :status.',
                ],
                'en' => [
                    'title' => 'Cleaning order updated',
                    'body' => 'Cleaning booking :booking_number was updated to status :status.',
                ],
            ],
        ],
        'cleaning.booking.search_expired' => [
            'legacy_type' => 'cleaning_booking_search_expired',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'انتهت مهلة البحث عن عمال',
                    'body' => 'لم يقبل أي عامل طلب التنظيف رقم :booking_number خلال 6 ساعات. افتح الطلب لإعادة إرساله أو إلغائه.',
                ],
                'en' => [
                    'title' => 'Worker search timed out',
                    'body' => 'No worker accepted booking :booking_number within six hours. Open the order to retry or cancel.',
                ],
            ],
        ],
        // V3 shortage escalation is not V2's retry-or-cancel timeout.
        // Only durable in-app database delivery is enabled at this phase;
        // Push is a separate transport with its own delivery verification.
        'cleaning.v3.visit.preferred_worker_decision' => [
            'legacy_type' => 'cleaning_v3_preferred_worker_decision',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'اختر عاملاً بديلاً',
                    'body' => 'لم يؤكد جميع العمال المفضلين زيارة طلب :booking_number. اختر بديلاً قبل انتهاء المهلة أو اسمح بالبحث عن عامل متاح.',
                ],
                'en' => [
                    'title' => 'Choose a replacement worker',
                    'body' => 'Not all preferred workers accepted booking :booking_number. Choose a replacement before the deadline or open the remaining seats.',
                ],
            ],
        ],
        'cleaning.v3.visit.shortage_customer' => [
            'legacy_type' => 'cleaning_v3_visit_shortage_customer',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'فريق زيارة التنظيف لم يكتمل بعد',
                    'body' => 'مرّت 6 ساعات على البحث لزيارة رقم :sequence من طلب :booking_number وما زال ينقصها :remaining_workers عامل. تم إبلاغ الإدارة والمتابعة مستمرة.',
                ],
                'en' => [
                    'title' => 'Cleaning visit team is not complete yet',
                    'body' => 'Six hours have elapsed for visit :sequence of booking :booking_number. :remaining_workers workers are still needed. The team search continues.',
                ],
            ],
        ],
        'cleaning.v3.visit.shortage_admin' => [
            'legacy_type' => 'cleaning_v3_visit_shortage_admin',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'تصعيد نقص عمال زيارة V3',
                    'body' => 'لم يكتمل فريق الزيارة رقم :sequence من الطلب :booking_number بعد 6 ساعات. العمال الناقصون: :remaining_workers. يرجى مراجعة لوحة الزيارات.',
                ],
                'en' => [
                    'title' => 'V3 cleaning visit staffing escalation',
                    'body' => 'Visit :sequence of booking :booking_number remains understaffed after six hours. Missing workers: :remaining_workers.',
                ],
            ],
        ],
        'cleaning.booking.worker_assigned' => [
            'legacy_type' => 'worker_assigned',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم تعيين عامل',
                    'body' => 'تم تعيين عامل للحجز رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Worker assigned',
                    'body' => 'A worker has been assigned to booking :booking_number.',
                ],
            ],
        ],
        'cleaning.booking.worker_confirmed' => [
            'legacy_type' => 'worker_confirmed',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم تأكيد العامل',
                    'body' => 'أكد العامل حجز التنظيف رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Worker confirmed',
                    'body' => 'A worker confirmed booking :booking_number.',
                ],
            ],
        ],
        'cleaning.booking.worker_rejected' => [
            'legacy_type' => 'worker_rejected',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'رفض العامل الطلب',
                    'body' => 'رفض مقدم الخدمة الطلب رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Worker rejected order',
                    'body' => 'The service provider rejected booking :booking_number.',
                ],
            ],
        ],
        'cleaning.booking.preferred_worker_rejected' => [
            'legacy_type' => 'preferred_worker_rejected',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'رفض العامل المخصص الطلب',
                    'body' => 'رفض العامل المخصص الطلب، وتم تحويله إلى طلب عام. نبحث الآن عن عامل بديل.',
                ],
                'en' => [
                    'title' => 'Preferred worker declined',
                    'body' => 'The preferred worker declined the order. We changed it to a public request and are looking for another worker.',
                ],
            ],
        ],
        'cleaning.booking.preferred_worker_rejected_decision_required' => [
            'legacy_type' => 'preferred_worker_rejection_decision_required',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'رفض العامل المخصص الطلب',
                    'body' => 'رفض العامل المخصص الطلب. افتح التطبيق لتحويله إلى طلب عام أو إلغائه بدون رسوم.',
                ],
                'en' => [
                    'title' => 'Preferred worker declined',
                    'body' => 'The preferred worker declined the order. Open the app to make it a public request or cancel it without fees.',
                ],
            ],
        ],
        'cleaning.booking.worker_started_travel' => [
            'legacy_type' => 'worker_started_travel',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'العامل في الطريق',
                    'body' => 'بدأ العامل التوجه إلى حجز التنظيف رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Worker is on the way',
                    'body' => 'The worker started travel for booking :booking_number.',
                ],
            ],
        ],
        'cleaning.booking.worker_arrived' => [
            'legacy_type' => 'worker_arrived',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'وصل العامل',
                    'body' => 'وصل العامل إلى موقع حجز التنظيف رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Worker arrived',
                    'body' => 'The worker arrived for booking :booking_number.',
                ],
            ],
        ],
        'cleaning.booking.start_verified' => [
            'legacy_type' => 'start_verified',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم تأكيد بدء العمل',
                    'body' => 'أكد العميل بدء العمل لحجز التنظيف رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Arrival verified',
                    'body' => 'Customer verified start for booking :booking_number.',
                ],
            ],
        ],
        'cleaning.booking.completion_requested' => [
            'legacy_type' => 'completion_requested',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'طلب تأكيد الإكمال',
                    'body' => 'طلب العامل تأكيد إكمال حجز التنظيف رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Completion requested',
                    'body' => 'Worker requested completion confirmation for booking :booking_number.',
                ],
            ],
        ],
        'cleaning.booking.completion_approved' => [
            'legacy_type' => 'completion_approved',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم تأكيد الإكمال',
                    'body' => 'أكد العميل إكمال حجز التنظيف رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Completion approved',
                    'body' => 'Customer approved completion for booking :booking_number.',
                ],
            ],
        ],
        'cleaning.booking.completion_rejected' => [
            'legacy_type' => 'completion_rejected',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم رفض الإكمال',
                    'body' => 'رفض العميل إكمال حجز التنظيف رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Completion rejected',
                    'body' => 'Customer rejected completion for booking :booking_number.',
                ],
            ],
        ],
        'cleaning.booking.time_extension_requested' => [
            'legacy_type' => 'time_extension_requested',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'طلب تمديد وقت',
                    'body' => 'طلب العميل وقتاً إضافياً لحجز التنظيف رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Time extension requested',
                    'body' => 'Customer requested more time for booking :booking_number.',
                ],
            ],
        ],
        'cleaning.booking.order_cancelled' => [
            'legacy_type' => 'order_cancelled',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم إلغاء الطلب',
                    'body' => 'تم إلغاء حجز التنظيف رقم :booking_number.',
                ],
                'en' => [
                    'title' => 'Order cancelled',
                    'body' => 'Cleaning booking :booking_number was cancelled.',
                ],
            ],
        ],
        'cleaning.booking.admin_cancelled' => [
            'legacy_type' => 'admin_cancelled',
            'module' => 'cleaning',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم إلغاء الحجز',
                    'body' => 'تم إلغاء الحجز رقم :booking_number من قبل الإدارة.',
                ],
                'en' => [
                    'title' => 'Booking cancelled',
                    'body' => 'Booking :booking_number was cancelled by the administration.',
                ],
            ],
        ],
        'supermarket.smart_list.scheduled_order_sent' => [
            'legacy_type' => 'smart_list_scheduled_order_sent',
            'module' => 'supermarket',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم إرسال طلب القائمة الذكية',
                    'body' => 'تم إنشاء الطلب رقم :order_number من القائمة :smart_list_name وإرساله للمتجر.',
                ],
                'en' => [
                    'title' => 'Scheduled smart-list order sent',
                    'body' => 'Order :order_number was created from :smart_list_name and sent to the store.',
                ],
            ],
        ],
        'supermarket.smart_list.scheduled_order_failed' => [
            'legacy_type' => 'smart_list_scheduled_order_failed',
            'module' => 'supermarket',
            'category' => 'system',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'فشل تنفيذ الطلب المجدول',
                    'body' => 'تعذر إرسال طلب القائمة :smart_list_name. السبب: :reason',
                ],
                'en' => [
                    'title' => 'Scheduled order failed',
                    'body' => 'Could not send a scheduled order from :smart_list_name. Reason: :reason',
                ],
            ],
        ],
        'supermarket.order.rejected' => [
            'legacy_type' => 'supermarket_order_rejected',
            'module' => 'supermarket',
            'category' => 'orders',
            'priority' => 'normal',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'تم رفض الطلب',
                    'body' => 'تم رفض طلبك رقم :order_number.',
                ],
                'en' => [
                    'title' => 'Order rejected',
                    'body' => 'Your order :order_number was rejected.',
                ],
            ],
        ],
        'supermarket.store.trust_warning' => [
            'legacy_type' => 'store_trust_warning',
            'module' => 'supermarket',
            'category' => 'system',
            'priority' => 'high',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'تحذير مستوى الثقة',
                    'body' => 'انخفض مستوى الثقة للمتجر إلى :trust_score. يرجى مراجعة حالات الرفض الأخيرة.',
                ],
                'en' => [
                    'title' => 'Store trust warning',
                    'body' => 'Store trust score dropped to :trust_score. Please review recent rejections.',
                ],
            ],
        ],
        'supermarket.store.consecutive_rejections_alert' => [
            'legacy_type' => 'consecutive_rejections_alert',
            'module' => 'supermarket',
            'category' => 'system',
            'priority' => 'high',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'تنبيه رفض متكرر',
                    'body' => 'تم تسجيل :recent_cancelled_count رفض متتالي للطلبات في متجرك.',
                ],
                'en' => [
                    'title' => 'Consecutive rejections alert',
                    'body' => 'Your store has :recent_cancelled_count consecutive rejected orders.',
                ],
            ],
        ],
        'restaurant.owner.order_created' => [
            'legacy_type' => 'restaurant_owner_order_created',
            'module' => 'restaurant',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'طلب جديد للمطعم',
                    'body' => 'وصل طلب جديد رقم :order_number ويحتاج متابعة.',
                ],
                'en' => [
                    'title' => 'New restaurant order',
                    'body' => 'A new order :order_number needs your attention.',
                ],
            ],
        ],
        'restaurant.owner.order_cancelled' => [
            'legacy_type' => 'restaurant_owner_order_cancelled',
            'module' => 'restaurant',
            'category' => 'orders',
            'priority' => 'normal',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'تم إلغاء الطلب',
                    'body' => 'تم إلغاء الطلب رقم :order_number.',
                ],
                'en' => [
                    'title' => 'Order cancelled',
                    'body' => 'Order :order_number was cancelled.',
                ],
            ],
        ],
        'restaurant.owner.offer_performance' => [
            'legacy_type' => 'restaurant_owner_offer_performance',
            'module' => 'restaurant',
            'category' => 'offers',
            'priority' => 'normal',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'أداء العرض',
                    'body' => 'يوجد تحديث جديد على أداء العرض :offer_name.',
                ],
                'en' => [
                    'title' => 'Offer performance',
                    'body' => 'There is a new update for offer :offer_name performance.',
                ],
            ],
        ],
        'restaurant.owner.system_announcement' => [
            'legacy_type' => 'restaurant_owner_system_announcement',
            'module' => 'restaurant',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'إعلان نظام',
                    'body' => ':announcement',
                ],
                'en' => [
                    'title' => 'System announcement',
                    'body' => ':announcement',
                ],
            ],
        ],
        'user.account.reminder' => [
            'legacy_type' => 'account',
            'module' => 'user',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'تذكير بالحساب',
                    'body' => ':message',
                ],
                'en' => [
                    'title' => 'Account reminder',
                    'body' => ':message',
                ],
            ],
        ],
        'delivery.order.completed' => [
            'legacy_type' => 'delivery_order_completed',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'اكتمل الطلب',
                    'body' => 'اكتمل طلب التوصيل :order_number.',
                ],
                'en' => [
                    'title' => 'Order completed',
                    'body' => 'Delivery order :order_number has been completed.',
                ],
            ],
        ],
        'delivery.order.stopped' => [
            'legacy_type' => 'delivery_order_stopped',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'توقف التوزيع',
                    'body' => 'تعذر إسناد الطلب :order_number. السبب: :reason',
                ],
                'en' => [
                    'title' => 'Dispatch stopped',
                    'body' => 'Delivery order :order_number could not be assigned. Reason: :reason',
                ],
            ],
        ],
        'delivery.order.offer' => [
            'legacy_type' => 'delivery_order_offer',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'عرض توصيل جديد',
                    'body' => 'لديك عرض توصيل للطلب :order_number.',
                ],
                'en' => [
                    'title' => 'New delivery offer',
                    'body' => 'You have a delivery offer for order :order_number.',
                ],
            ],
        ],
        'delivery.order.offer_timed_out' => [
            'legacy_type' => 'delivery_order_offer_timed_out',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'انتهى وقت العرض',
                    'body' => 'انتهى وقت عرض الطلب :order_number.',
                ],
                'en' => [
                    'title' => 'Offer timed out',
                    'body' => 'The offer for order :order_number has expired.',
                ],
            ],
        ],
        'delivery.order.accepted' => [
            'legacy_type' => 'delivery_order_accepted',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم قبول الطلب',
                    'body' => 'قبل السائق الطلب :order_number.',
                ],
                'en' => [
                    'title' => 'Order accepted',
                    'body' => 'A driver accepted delivery order :order_number.',
                ],
            ],
        ],
        'delivery.order.assignment_recovered' => [
            'legacy_type' => 'delivery_assignment_recovered',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => ['title' => 'إعادة توزيع الطلب', 'body' => 'تم إلغاء الإسناد السابق للطلب :order_number وبدأ البحث عن سائق آخر.'],
                'en' => ['title' => 'Delivery reassigned for dispatch', 'body' => 'The prior assignment for :order_number was released. Driver search has restarted.'],
            ],
        ],
        'delivery.order.merchant_preparation_updated' => [
            'legacy_type' => 'delivery_order_merchant_preparation_updated',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تحديث وقت تجهيز الطلب',
                    'body' => 'تم تحديث وقت تجهيز الطلب :order_number.',
                ],
                'en' => [
                    'title' => 'Preparation time updated',
                    'body' => 'The preparation estimate for order :order_number was updated.',
                ],
            ],
        ],
        'delivery.order.merchant_ready' => [
            'legacy_type' => 'delivery_order_merchant_ready',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'الطلب جاهز للاستلام',
                    'body' => 'أصبح الطلب :order_number جاهزاً للاستلام.',
                ],
                'en' => [
                    'title' => 'Order ready for pickup',
                    'body' => 'Order :order_number is ready for pickup.',
                ],
            ],
        ],
        'delivery.dispute.opened' => [
            'legacy_type' => 'delivery_dispute_opened',
            'module' => 'delivery',
            'category' => 'system',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'نزاع جديد',
                    'body' => 'تم فتح نزاع :ticket_number على الطلب :order_number.',
                ],
                'en' => [
                    'title' => 'Dispute opened',
                    'body' => 'Dispute :ticket_number was opened for order :order_number.',
                ],
            ],
        ],
        'delivery.dispute.message' => [
            'legacy_type' => 'delivery_dispute_message',
            'module' => 'delivery',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => ['title' => 'رسالة من الإدارة', 'body' => 'تمت إضافة رسالة إلى النزاع :ticket_number للطلب :order_number.'],
                'en' => ['title' => 'Administration message', 'body' => 'A message was added to dispute :ticket_number for order :order_number.'],
            ],
        ],
        'delivery.dispute.resolved' => [
            'legacy_type' => 'delivery_dispute_resolved',
            'module' => 'delivery',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم تحديث النزاع',
                    'body' => 'تم تحديث النزاع :ticket_number للطلب :order_number إلى :status.',
                ],
                'en' => [
                    'title' => 'Dispute updated',
                    'body' => 'Dispute :ticket_number for order :order_number is now :status.',
                ],
            ],
        ],
        'delivery.dispute.rejected' => [
            'legacy_type' => 'delivery_dispute_rejected',
            'module' => 'delivery',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم رفض النزاع',
                    'body' => 'تم رفض النزاع :ticket_number للطلب :order_number.',
                ],
                'en' => [
                    'title' => 'Dispute rejected',
                    'body' => 'Dispute :ticket_number for order :order_number was rejected.',
                ],
            ],
        ],
        'delivery.order.started' => [
            'legacy_type' => 'delivery_order_started',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'بدء التوصيل',
                    'body' => 'بدأ السائق توصيل الطلب :order_number.',
                ],
                'en' => [
                    'title' => 'Delivery started',
                    'body' => 'The driver started delivery for order :order_number.',
                ],
            ],
        ],
        'delivery.order.picked_up' => [
            'legacy_type' => 'delivery_order_picked_up',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم الاستلام',
                    'body' => 'تم استلام الطلب :order_number من نقطة الإرسال.',
                ],
                'en' => [
                    'title' => 'Order picked up',
                    'body' => 'Order :order_number was picked up from the sender.',
                ],
            ],
        ],
        'delivery.order.delivered' => [
            'legacy_type' => 'delivery_order_delivered',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تم التسليم',
                    'body' => 'تم تسليم الطلب :order_number إلى المستلم.',
                ],
                'en' => [
                    'title' => 'Order delivered',
                    'body' => 'Order :order_number was delivered to the recipient.',
                ],
            ],
        ],
        'delivery.order.delivery_failed' => [
            'legacy_type' => 'delivery_order_delivery_failed',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تعذر تسليم الطلب',
                    'body' => 'تعذر تسليم الطلب :order_number وبدأت إعادته إلى المتجر.',
                ],
                'en' => [
                    'title' => 'Delivery failed',
                    'body' => 'Delivery of order :order_number failed and the return to merchant has started.',
                ],
            ],
        ],
        'delivery.order.returned_to_merchant' => [
            'legacy_type' => 'delivery_order_returned_to_merchant',
            'module' => 'delivery',
            'category' => 'orders',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تمت إعادة الطلب للمتجر',
                    'body' => 'تمت إعادة الطلب :order_number إلى المتجر بعد تعذر التسليم.',
                ],
                'en' => [
                    'title' => 'Order returned to merchant',
                    'body' => 'Order :order_number was returned to the merchant after a failed delivery.',
                ],
            ],
        ],
        'delivery.driver.trust_changed' => [
            'legacy_type' => 'delivery_driver_trust_changed',
            'module' => 'delivery',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'تحديث نقاط الثقة',
                    'body' => 'نقاط الثقة: :delta (الإجمالي :score).',
                ],
                'en' => [
                    'title' => 'Trust score updated',
                    'body' => 'Trust score changed by :delta (now :score).',
                ],
            ],
        ],
        'delivery.financial.collection_posted' => [
            'legacy_type' => 'delivery_financial_collection_posted',
            'module' => 'delivery',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'تم تسجيل تحصيل',
                    'body' => 'تم تسجيل تحصيل بقيمة :amount لـ :company_name.',
                ],
                'en' => [
                    'title' => 'Collection recorded',
                    'body' => 'A collection of :amount was recorded for :company_name.',
                ],
            ],
        ],
        'delivery.driver.work_restricted' => [
            'legacy_type' => 'delivery_driver_work_restricted',
            'module' => 'delivery',
            'category' => 'system',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => ['title' => 'الطلبات الجديدة مقيّدة', 'body' => 'بلغت الشركة الحد المالي. أكمل الطلب الحالي أو أعده للمتجر إن كان لديك طلب نشط.'],
                'en' => ['title' => 'New deliveries restricted', 'body' => 'The company reached its financial limit. Finish or return any active delivery.'],
            ],
        ],
        'delivery.driver.work_restored' => [
            'legacy_type' => 'delivery_driver_work_restored',
            'module' => 'delivery',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => ['title' => 'تحديث حالة الشركة', 'body' => 'زالت القيود المالية للشركة. تحقق من توفر حسابك لاستقبال الطلبات.'],
                'en' => ['title' => 'Company status updated', 'body' => 'The company financial restriction cleared. Check your own eligibility for new deliveries.'],
            ],
        ],
        'delivery.financial.suspended' => [
            'legacy_type' => 'delivery_financial_suspended',
            'module' => 'delivery',
            'category' => 'system',
            'priority' => 'high',
            'channels' => ['database', 'push'],
            'templates' => [
                'ar' => [
                    'title' => 'إيقاف مالي',
                    'body' => 'بلغت :company_name الحد المالي (الرصيد :balance / الحد :limit).',
                ],
                'en' => [
                    'title' => 'Financial suspension',
                    'body' => ':company_name reached the financial limit (balance :balance / limit :limit).',
                ],
            ],
        ],
        'delivery.financial.reactivated' => [
            'legacy_type' => 'delivery_financial_reactivated',
            'module' => 'delivery',
            'category' => 'system',
            'priority' => 'normal',
            'channels' => ['database'],
            'templates' => [
                'ar' => [
                    'title' => 'إعادة تفعيل الحساب المالي',
                    'body' => ':company_name أصبحت دون الحد المالي ويمكنها التوزيع مجدداً.',
                ],
                'en' => [
                    'title' => 'Financial account reactivated',
                    'body' => ':company_name is below the financial limit and can dispatch again.',
                ],
            ],
        ],
    ],
];
