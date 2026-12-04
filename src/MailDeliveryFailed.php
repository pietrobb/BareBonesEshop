<?php

/** R73: a mail the provider refused (SMTP down, a 4xx answer): the job sending it is queued again (WorkerJobs::requeueMailAfterError()). */
class MailDeliveryFailed extends RuntimeException {}
