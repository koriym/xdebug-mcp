# Run from the repository root: vhs docs/images/xstep.tape
Output docs/images/xstep.gif

Set Shell bash
Set FontSize 18
Set Width 1200
Set Height 720
Set Padding 20
Set Theme "Dracula"
Set TypingSpeed 40ms

Hide
Type `export PATH="$PWD/bin:$PATH" PS1='$ ' && clear`
Enter
Show

Type "php demo/buggy.php"
Enter
Sleep 2.5s

Type "# Why 20? Stop at the return and look."
Enter
Sleep 1s

Type "xstep --break=demo/buggy.php:34 -- php demo/buggy.php | jq '.breaks[0] | {stack, variables}'"
Sleep 500ms
Enter
Sleep 7s
