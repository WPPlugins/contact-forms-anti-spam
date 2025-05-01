<?php
/**
 * Provide a admin area view for the plugin
 */
$spamcounter = get_option( 'spamcounter' );
$errorlog = get_option( 'errorlog' ) ? get_option( 'errorlog' )  : "Empty";
?>
<div class="wrap">
      <div id="icon-themes" class="icon32"></div>  
      <h2>Let's stop the SPAM</h2>  
      <!--NEED THE settings_errors below so that the errors/success messages are shown after submission - wasn't working once we started using add_menu_page and stopped using add_options_page so needed this-->
      <?php settings_errors(); ?>  
      <form method="POST" action="options.php"> 
        <h2>Blacklist words by input fields</h2>
        <p>Add specific words that you consider as spam to those area fields and it will block the lead</p>
        <p>When an input contains any of these words in each field, the form validation will not accept it (Validation erorr)</p>
        <p>You can add multiple words, one word per line.</p>
        <div style="background: #ffd9d9;padding: 2px 15px;color: #000;">
        <p>Use this plugin with caution and only if you understand the risk, blacklisting general words can lead to the termination of valid leads.</p>
        </div>
			<?php
          if($spamcounter > 0){?>
          	<p>You blocked <?php echo $spamcounter; ?> spam so far =)</p>
          <?php } 
                
         
        settings_fields( 'settings_page_general_settings_page' );
        do_settings_sections( 'settings_page_general_settings' );
        ?>
        <!--<div style="display: none;" id="bonus-sec">-->
        </div> <!-- open in the php Class -->
      <?php

      submit_button(); ?>  
      </form> 


	<div style="background: #e8e8e8; padding: 20px;  text-align: center;">
	<h3>Did you like the plugin?</h3>
	<p>I'm a developer, and I'm developing pure free plugins! <br>Why?
<br>because I love it!
</p>
	<p>I plan to develop this plugin more, But I would like to use your help.<br>
For every 10 donations, I will upload a newer version of this plugin!
</p>
	<a href="https://paypal.me/yonifre" target="_blank">Donate here 🙂</a>
<p>Do you Have an idea how to improve this pluing? 
Share with me by Email - <a href="mailto:yonifre@gmail.com" target="_blank">yonifre@gmail.com</a></p></div>

<script>
      function show_hide_bonus_sec() {
        var checkBox = document.getElementById("sprade_love");
        var text = document.getElementById("bonus-sec");
        if (checkBox.checked == true){
          text.style.display = "block";
        } else {
          text.style.display = "none";
        }
      }
    </script>

</div>