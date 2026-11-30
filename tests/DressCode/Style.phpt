<?php declare(strict_types=1);

use DressCode\Style;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('the unit of indentation is the one most lines are indented by', function () {
	Assert::same("\t", Style::detectIndent("<?php\nf();\n"));
	Assert::same("\t", Style::detectIndent("<?php\n\tf();\n\t\tg();\n    h();\n"));
	Assert::same('    ', Style::detectIndent("<?php\r\n    f();\r\n        g();\r\n     * doc\r\n    \r\n"));
	Assert::same('  ', Style::detectIndent("<?php\n  f();\n    g();\n      h();\n    i();\n"));
	Assert::same('    ', Style::detectIndent("<?php\n    f();\n        g();\n            h();\n      aligned();\n"));
	Assert::same("\t", Style::detectIndent("<?php\n\tf();\n    g();\n")); // a tie
});
