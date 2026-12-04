# Email

## 開発環境

`docker/php83` は shippinno/shippinno-php7.4 の `docker/php83`（`feature/php83-laravel11` のコミット `ad52754`）をそのまま写したもので、本体と同じ PHP・拡張・php.ini でテストできる。ここだけで書き換えず、本体側の変更に合わせて写し直す。

手順は bash で実行する。社内の依存（`tanigami/value-objects`）は `repositories` に書いた GitHub のリポジトリから取得するので、GitHub のトークンを渡す。

```bash
# 依存の取得（トークンは画面やファイルに残さない）
read -rsp 'GitHub token: ' GH_TOKEN; echo
docker compose run --rm -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer \
  -e COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$GH_TOKEN\"}}" php composer install
unset GH_TOKEN

# テスト
docker compose run --rm -u "$(id -u):$(id -g)" php vendor/bin/phpunit
```

## Installation

```sh
$ composer require shippinno/email
```

## Usage

Use a `SendEmail` to send an `Email`. It reattempts to send if `$maxAttempts` attribute is set.

```php
use Shippinno\Email\SymfonyMailer\SymfonyMailerSendEmail;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Tanigami\ValueObjects\Web\Email;

$sendEmail = new SymfonyMailerSendEmail(
    new Mailer(Transport::fromDsn('smtp://...')),
    false,  // ignores SMTP configuration
    $logger // Psr\Log\LoggerInterface (optional)
);
$sendEmail->execute(
    new Email(...),
    3 // max attempts
);
```

Pass a `SmtpConfiguration` as the third argument of `execute()` to send through another SMTP server instead of the default mailer. It is ignored when the second argument of the constructor is `true`.

```php
use Shippinno\Email\SmtpConfiguration;

$sendEmail->execute(new Email(...), 3, new SmtpConfiguration('smtp.example.com', 587, 'username', 'password'));
```

### Dealing with non RFC email address

#### Symfony Mailer

Symfony Mailer rejects non RFC compliant email addresses (e.g. `email.@example.com`) by default.

`SymfonyMailerSendEmail` relaxes the email address validation of `Symfony\Component\Mime\Address` when it is instantiated, so that such addresses (e.g. Japanese mobile carrier addresses) can be sent to. Totally wrong addresses (e.g. `ThisIsNotEmailAddressAtAll`) are still rejected: an address must match `/^.+\@\S+\.\S+$/`. Note that this affects every `Address` in the process, since the validator is a static property.

#### `EmailAddress` object

`Tanigami\ValueObjects\Web\EmailAddress` requires its value to be RFC compliant by default. You can have it soft validate by setting the second attribute of the constructor to `true`.

```php
new EmailAddress('email..@example.com') // => InvalidArgumentException
new EmailAddress('email..@example.com', true); // => OK
```
